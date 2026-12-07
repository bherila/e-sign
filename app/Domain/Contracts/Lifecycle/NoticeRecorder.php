<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Lifecycle;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\InstrumentSource;
use App\Domain\Contracts\Enums\SourceVerification;
use App\Domain\Contracts\Enums\TermField;
use App\Domain\Contracts\History\HistoryFlags;
use App\Domain\Contracts\History\InstrumentPlacement;
use App\Domain\Contracts\Import\ImportedDocuments;
use App\Domain\Contracts\Import\ImportRefused;
use App\Domain\Contracts\Import\InvalidImport;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ImportedRecord;
use App\Domain\Contracts\Status\ContractStatusRefresher;
use App\Domain\Contracts\Terms\ContractClock;
use App\Domain\Contracts\Terms\InvalidContractTerms;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Records a notice nobody signed: a termination, a non-renewal notice, or another notice that was
 * given, with the day it takes effect, a reason, and optionally the letter itself.
 *
 * ## A source of its own
 *
 * The instrument's source is `recorded` — neither signed here nor an agreement executed
 * elsewhere, and labelled "Recorded — not signed" — and its reason is the instrument's `note`. The
 * letter, when there is one, arrives as bytes or as an upload received through the upload-first
 * route (used once, inside the transaction, as an import uses one), and is kept exactly as an
 * imported document is: byte for byte, under the
 * same content-addressed key, as an {@see ImportedRecord} the instrument names. That record's
 * source system is {@see self::SOURCE_SYSTEM}, which no import can use (an import's must start
 * with a letter or digit), and its source id the instrument's own id. So the download, retention
 * and legal hold that already cover imported documents cover a notice's letter too, with no
 * second storage scheme.
 *
 * ## What it changes
 *
 * In one transaction, under the contract's row lock: the instrument goes in date order by the day
 * the notice was given ({@see InstrumentPlacement}); a termination's effective date becomes the
 * `termination_effective_date` term through {@see TermsRecorder}, so the status derives from it —
 * a date the terms make impossible refuses the whole record, as it does for an import; a
 * non-renewal notice needs no term, because the status already reads every non-renewal notice's
 * effective date; then the history flags are re-evaluated and the status refreshed. Audited as
 * `contracts.instrument_attached` with source `recorded` and the reason.
 *
 * A legal hold does not stop it: a hold forbids deleting, and covers the new instrument.
 *
 * Authorization is the caller's.
 */
final readonly class NoticeRecorder
{
    /** The imported-record source system of a recorded notice's letter. Unusable by an import. */
    public const SOURCE_SYSTEM = '#recorded-notice';

    public function __construct(
        private ConnectionInterface $db,
        private ImportedDocuments $documents,
        private InstrumentPlacement $placement,
        private TermsRecorder $terms,
        private HistoryFlags $flags,
        private ContractStatusRefresher $refresher,
        private ContractClock $clock,
        private AuditRecorder $audit,
    ) {}

    /**
     * @throws InvalidImport the document is not a PDF, or too large.
     * @throws ImportRefused a stored copy of the same bytes no longer matches them.
     * @throws InvalidContractTerms a termination date the contract's terms make impossible.
     */
    public function record(Contract $contract, NoticeRequest $request, AuditActor $actor): ContractInstrument
    {
        /** @var Workspace $workspace */
        $workspace = Workspace::query()->findOrFail($contract->workspace_id);

        // Stored before the transaction, under a content-addressed key: a rollback leaves at worst
        // an object nothing names, which the next store of the same bytes reuses. An upload's
        // bytes are already stored; they are checked to still be there as received.
        $upload = $request->documentId === null ? null : $this->documents->usableUpload($workspace, $request->documentId);
        $stored = match (true) {
            $upload !== null => $this->documents->storedUpload($upload),
            $request->documentBytes !== null => $this->documents->store($workspace, $request->documentBytes),
            default => null,
        };

        $instrument = $this->db->transaction(function () use ($contract, $request, $actor, $stored, $upload, $workspace): ContractInstrument {
            /** @var Contract $locked */
            $locked = Contract::query()->whereKey($contract->getKey())->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now();
            $publicId = (string) Str::ulid();
            $given = $request->givenOn ?? $this->clock->today();

            $record = null;

            if ($upload !== null) {
                // Used once: two notices racing for one upload cannot both have it, and a notice
                // that rolls back leaves it usable.
                $this->documents->consume($upload);
            }

            if ($stored !== null) {
                $record = new ImportedRecord([
                    'workspace_id' => $workspace->getKey(),
                    'disk' => $stored->disk,
                    'path' => $stored->path,
                    'sha256' => $stored->sha256,
                    'bytes' => $stored->bytes,
                    'file_name' => $request->fileName ?? $upload?->file_name,
                    'source_system' => self::SOURCE_SYSTEM,
                    'source_id' => $publicId,
                    'verification' => SourceVerification::Unverifiable,
                    'note' => $request->reason,
                    'fingerprint' => [
                        'document_sha256' => $stored->sha256,
                        'recorded_notice' => $publicId,
                        'kind' => $request->kind->value,
                    ],
                    'upload_id' => $upload?->public_id,
                    'imported_by_type' => $actor->type,
                    'imported_by_id' => $actor->id,
                    'imported_by_label' => $actor->label,
                    'imported_at' => $now,
                ]);
                $record->save();
            }

            [$sequence, $renumbered] = $this->placement->makeRoom($locked, $given, $request->effectiveOn);

            $instrument = new ContractInstrument([
                'contract_id' => $locked->getKey(),
                'sequence' => $sequence,
                'kind' => $request->kind,
                'restates' => false,
                'source' => InstrumentSource::Recorded,
                'imported_record_id' => $record?->getKey(),
                'executed_at' => $given->midnight(),
                'effective_at' => $request->effectiveOn->midnight(),
                'attached_by_type' => $actor->type,
                'attached_by_id' => $actor->id,
                'attached_by_label' => $actor->label,
                'attached_at' => $now,
                'note' => $request->reason,
            ]);
            $instrument->public_id = $publicId;
            $instrument->save();

            $this->audit->record($actor, ContractRecorder::INSTRUMENT_ATTACHED, $instrument, [
                'contract' => $locked->public_id,
                'instrument' => $instrument->public_id,
                'kind' => $instrument->kind->value,
                'restates' => false,
                'source' => $instrument->source->value,
                'reason' => $request->reason,
                'document_sha256' => $record?->sha256,
                'imported_record' => $record?->public_id,
                'sequence' => $instrument->sequence,
                'renumbered' => $renumbered,
                'executed_at' => $instrument->executed_at?->toIso8601String(),
                'effective_at' => $instrument->effective_at?->toIso8601String(),
            ]);

            if ($request->kind === InstrumentKind::Termination) {
                $this->terms->set(
                    $instrument,
                    [TermField::TerminationEffectiveDate->value => $request->effectiveOn->value],
                    $request->reason,
                    $actor,
                );
            }

            $this->flags->apply($locked, $actor);
            $this->refresher->refresh($locked, null, $actor);

            return $instrument->setRelation('importedRecord', $record)->setRelation('contract', $locked->refresh());
        });

        if ($request->documentBytes !== null) {
            // As an import does: the bytes were written before the record existed, so a purge of
            // an ended contract naming the same content-addressed object could have removed them
            // in between. Now the record holds the object; put it back if it went.
            $this->documents->ensureStored($workspace, $request->documentBytes);
        }

        return $instrument;
    }
}

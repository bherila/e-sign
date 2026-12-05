<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\InstrumentSource;
use App\Domain\Contracts\Enums\SourceVerification;
use App\Domain\Contracts\History\HistoryFlags;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractImportUpload;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ImportedRecord;
use App\Domain\Contracts\Status\ContractStatusRefresher;
use App\Domain\Contracts\Terms\ContractClock;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Contracts\Terms\TermsSnapshot;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

/**
 * Imports one document executed somewhere else into a contract's history. The one way an
 * imported instrument is created: the native API, the manifest and the web form all call it.
 *
 * ## What it does, in one transaction
 *
 * 1. Finds the contract the request names — by id or by reference — or starts one: always for
 *    an original naming neither, and for any kind naming a reference no contract has yet (that is
 *    how a manifest group whose original is missing still becomes one contract).
 * 2. Uses the upload, if the document was uploaded first, and writes the {@see ImportedRecord}:
 *    our own SHA-256 over the bytes, the source system and id, the source's digest and what
 *    comparing it found.
 * 3. Attaches the instrument **in date order** — after every instrument executed (then effective)
 *    on or before it, renumbering the later ones — because the terms fold reads instruments in
 *    `sequence` order, and an original found after its amendments must still come first.
 * 4. Records any terms through {@see TermsRecorder}, the one writer of terms.
 * 5. Raises or clears the history flags ({@see HistoryFlags}) and refreshes the status.
 *
 * Every step is audited. The PDF's bytes are stored (and read back) before the transaction, under
 * a content-addressed key, so a rollback leaves at worst an object nothing refers to and that the
 * next import of the same bytes reuses.
 *
 * ## Idempotent on (workspace, source system, source id)
 *
 * A second import of the same source returns what the first created and writes nothing, provided
 * it describes the same import ({@see ImportRequest::fingerprint()}). One that describes something
 * else is refused as `import_conflict`, naming what differs. Two racing imports of one source end
 * at the unique index: the loser rolls back whole and answers as a repeat.
 *
 * Authorization is the caller's.
 */
final readonly class ContractImporter
{
    public const DOCUMENT_IMPORTED = 'contracts.document_imported';

    public function __construct(
        private ConnectionInterface $db,
        private ImportedDocuments $documents,
        private TermsRecorder $terms,
        private ContractStatusRefresher $refresher,
        private HistoryFlags $flags,
        private ContractClock $clock,
        private AuditRecorder $audit,
    ) {}

    /**
     * @throws InvalidImport
     * @throws ImportRefused
     */
    public function import(Workspace $workspace, ImportRequest $request, AuditActor $actor): ImportOutcome
    {
        $existing = $this->existing($workspace, $request);

        if ($existing !== null) {
            return $this->repeat($workspace, $existing, $request);
        }

        [$stored, $upload] = $this->document($workspace, $request);

        try {
            $outcome = $this->attempt($workspace, $request, $stored, $upload, $actor);
        } catch (UniqueConstraintViolationException $race) {
            // Another import of the same source, or one starting a contract under the same new
            // reference, committed between the lookups and the inserts. Everything this attempt
            // wrote rolled back.
            $existing = $this->existing($workspace, $request);

            if ($existing !== null) {
                return $this->repeat($workspace, $existing, $request);
            }

            $outcome = $this->attempt($workspace, $request, $stored, $upload, $actor);
        }

        if ($outcome->outcome !== ImportOutcome::ALREADY_IMPORTED && $request->inlineBytes !== null) {
            // The bytes were written before the record existed, so a retention purge of an ended
            // contract naming the same content-addressed object could have removed them in
            // between. Now the record holds the object; put it back if it went.
            $this->documents->ensureStored($workspace, $request->inlineBytes);
        }

        return $outcome;
    }

    /**
     * One transaction. A concurrent import of the same source found inside it ({@see
     * ImportedMeanwhile}) rolls it back, whatever it had started, and is answered as a repeat.
     *
     * @throws InvalidImport
     * @throws ImportRefused
     */
    private function attempt(
        Workspace $workspace,
        ImportRequest $request,
        StoredDocument $stored,
        ?ContractImportUpload $upload,
        AuditActor $actor,
    ): ImportOutcome {
        try {
            return $this->db->transaction(fn (): ImportOutcome => $this->create($workspace, $request, $stored, $upload, $actor));
        } catch (ImportedMeanwhile $meanwhile) {
            return $this->repeat($workspace, $meanwhile->record, $request);
        }
    }

    /**
     * The record already imported under this source, if any. `$locking` reads it with a shared
     * lock, which sees the latest committed row rather than the transaction's snapshot.
     */
    private function existing(Workspace $workspace, ImportRequest $request, bool $locking = false): ?ImportedRecord
    {
        $query = ImportedRecord::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('source_system', $request->sourceSystem)
            ->where('source_id', $request->sourceId);

        return ($locking ? $query->sharedLock() : $query)->first();
    }

    /**
     * @throws ImportRefused
     */
    private function repeat(Workspace $workspace, ImportedRecord $existing, ImportRequest $request): ImportOutcome
    {
        $sha256 = match (true) {
            $request->inlineBytes !== null => hash('sha256', $request->inlineBytes),
            $request->documentId === $existing->upload_id => $existing->sha256,
            default => $this->documents->digestOfUpload($workspace, (string) $request->documentId),
        };

        if ($sha256 === null) {
            throw ImportedDocuments::uploadNotFound((string) $request->documentId);
        }

        $instrument = $existing->instrument()->with('contract')->firstOrFail();
        /** @var Contract $contract */
        $contract = $instrument->contract;

        $differences = ImportRequest::differences($existing->fingerprint, $request->fingerprint($sha256));

        if ($differences !== []) {
            throw new ImportRefused(
                ImportRefused::CONFLICT,
                sprintf(
                    'Source %s / %s was already imported, as something different: %s %s. Re-sending an import changes '
                    .'nothing; to import a different document, give it a source id of its own.',
                    $request->sourceSystem,
                    $request->sourceId,
                    implode(', ', $differences),
                    count($differences) === 1 ? 'differs' : 'differ',
                ),
                [
                    'differences' => $differences,
                    'imported_record_id' => $existing->public_id,
                    'instrument_id' => $instrument->public_id,
                    'contract_id' => $contract->public_id,
                ],
            );
        }

        return new ImportOutcome(ImportOutcome::ALREADY_IMPORTED, $contract, $instrument->setRelation('importedRecord', $existing), $existing);
    }

    /**
     * The stored bytes, and the upload they came from if any.
     *
     * @return array{StoredDocument, ContractImportUpload|null}
     *
     * @throws InvalidImport
     * @throws ImportRefused
     */
    private function document(Workspace $workspace, ImportRequest $request): array
    {
        if ($request->inlineBytes !== null) {
            return [$this->documents->store($workspace, $request->inlineBytes), null];
        }

        $upload = $this->documents->usableUpload($workspace, (string) $request->documentId);

        return [$this->documents->storedUpload($upload), $upload];
    }

    /**
     * @throws InvalidImport
     * @throws ImportRefused
     */
    private function create(
        Workspace $workspace,
        ImportRequest $request,
        StoredDocument $stored,
        ?ContractImportUpload $upload,
        AuditActor $actor,
    ): ImportOutcome {
        [$contract, $created] = $this->contractFor($workspace, $request, $actor);

        if ($upload !== null) {
            try {
                $this->documents->consume($upload);
            } catch (ImportRefused $taken) {
                // Another request claimed the upload after this one found it usable. If that was
                // an import of this same source, this is a repeat: leave the transaction, rolling
                // back anything this attempt started (a provisional contract), and answer it as one.
                $already = $this->existing($workspace, $request, locking: true);

                if ($already !== null) {
                    throw new ImportedMeanwhile($already);
                }

                throw $taken;
            }
        }

        $now = CarbonImmutable::now();
        $record = new ImportedRecord([
            'workspace_id' => $workspace->getKey(),
            'disk' => $stored->disk,
            'path' => $stored->path,
            'sha256' => $stored->sha256,
            'bytes' => $stored->bytes,
            'file_name' => $request->fileName ?? $upload?->file_name,
            'source_system' => $request->sourceSystem,
            'source_id' => $request->sourceId,
            'source_hash' => $request->sourceHash,
            'source_hash_algorithm' => $request->sourceHashAlgorithm,
            'verification' => $this->verify($request, $stored),
            'note' => $request->note,
            'fingerprint' => $request->fingerprint($stored->sha256),
            'upload_id' => $upload?->public_id,
            'imported_by_type' => $actor->type,
            'imported_by_id' => $actor->id,
            'imported_by_label' => $actor->label,
            'imported_at' => $now,
        ]);
        $record->save();

        [$sequence, $renumbered] = $this->makeRoom($contract, $request->executedOn, $request->effectiveOn);

        $instrument = new ContractInstrument([
            'contract_id' => $contract->getKey(),
            'sequence' => $sequence,
            'kind' => $request->kind,
            'restates' => $request->restates,
            'source' => InstrumentSource::Imported,
            'imported_record_id' => $record->getKey(),
            'executed_at' => $request->executedOn->midnight(),
            'effective_at' => $request->effectiveOn?->midnight(),
            'attached_by_type' => $actor->type,
            'attached_by_id' => $actor->id,
            'attached_by_label' => $actor->label,
            'attached_at' => $now,
        ]);
        $instrument->save();

        $this->audit->record($actor, self::DOCUMENT_IMPORTED, $record, [
            'imported_record' => $record->public_id,
            'contract' => $contract->public_id,
            'workspace_id' => $workspace->getKey(),
            'sha256' => $record->sha256,
            'bytes' => $record->bytes,
            'source_system' => $record->source_system,
            'source_id' => $record->source_id,
            'source_hash_algorithm' => $record->source_hash_algorithm,
            'verification' => $record->verification->value,
            'embedded_signatures' => ImportedRecord::EMBEDDED_SIGNATURES,
            'upload' => $record->upload_id,
            'note' => $record->note,
        ]);

        $this->audit->record($actor, ContractRecorder::INSTRUMENT_ATTACHED, $instrument, [
            'contract' => $contract->public_id,
            'instrument' => $instrument->public_id,
            'kind' => $instrument->kind->value,
            'restates' => $instrument->restates,
            'source' => $instrument->source->value,
            'imported_record' => $record->public_id,
            'sequence' => $instrument->sequence,
            'renumbered' => $renumbered,
            'executed_at' => $instrument->executed_at?->toIso8601String(),
            'effective_at' => $instrument->effective_at?->toIso8601String(),
        ]);

        if ($request->terms !== []) {
            $this->terms->set($instrument, $request->terms, $request->note ?? 'Recorded with the imported document.', $actor);
        }

        $this->flags->apply($contract, $actor);
        $this->refresher->refresh($contract, null, $actor);

        return new ImportOutcome(
            $created ? ImportOutcome::CREATED : ImportOutcome::ATTACHED,
            $contract->refresh(),
            $instrument->setRelation('importedRecord', $record),
            $record,
        );
    }

    /**
     * The contract the import goes into, locked, and whether this import started it.
     *
     * @return array{Contract, bool}
     *
     * @throws InvalidImport
     * @throws ImportRefused
     */
    private function contractFor(Workspace $workspace, ImportRequest $request, AuditActor $actor): array
    {
        $contract = null;

        if ($request->contractId !== null) {
            $contract = Contract::query()
                ->where('workspace_id', $workspace->getKey())
                ->where('public_id', $request->contractId)
                ->lockForUpdate()
                ->first() ?? throw ImportRefused::notFound('contract', 'No contract with that id exists in this workspace.');
        } elseif ($request->contractReference !== null) {
            $contract = Contract::query()
                ->where('workspace_id', $workspace->getKey())
                ->where('reference', $request->contractReference)
                ->lockForUpdate()
                ->first();
        }

        if ($contract !== null) {
            // An identical import may have committed between the look-up in import() and this
            // lock. It went into this contract (the one it names), so holding the lock now, the
            // source is seen as it is; a repeat is answered as one rather than refused below.
            $already = $this->existing($workspace, $request, locking: true);

            if ($already !== null) {
                throw new ImportedMeanwhile($already);
            }

            if ($request->kind === InstrumentKind::Original) {
                $original = ContractInstrument::query()
                    ->where('contract_id', $contract->getKey())
                    ->where('kind', InstrumentKind::Original->value)
                    ->first();

                if ($original !== null) {
                    throw new ImportRefused(
                        ImportRefused::HAS_ORIGINAL,
                        sprintf(
                            'Contract %s already has an original (#%d). Import this document as another kind, or into '
                            .'a contract of its own under a different reference.',
                            $contract->reference ?? $contract->public_id,
                            $original->sequence,
                        ),
                        ['contract_id' => $contract->public_id, 'instrument_id' => $original->public_id],
                    );
                }
            }

            return [$contract, false];
        }

        if ($request->title === null) {
            throw InvalidImport::field('title', $request->contractReference === null
                ? 'An original starts a new contract: give it a title.'
                : sprintf('No contract has the reference %s in this workspace yet. Give a title to start one, or name an existing contract.', $request->contractReference));
        }

        $contract = new Contract([
            'workspace_id' => $workspace->getKey(),
            'title' => $request->title,
            'counterparties' => $request->counterparties,
            'reference' => $request->contractReference,
            'status' => ContractStatus::Active,
            'flags' => null,
        ]);
        $contract->save();

        $this->audit->record($actor, ContractRecorder::CONTRACT_CREATED, $contract, [
            'contract' => $contract->public_id,
            'workspace_id' => $contract->workspace_id,
            'title' => $contract->title,
            'reference' => $contract->reference,
            'status' => $contract->status->value,
            'from_import' => ['source_system' => $request->sourceSystem, 'source_id' => $request->sourceId],
        ]);

        return [$contract, true];
    }

    /**
     * Where the new instrument goes in date order, renumbering the instruments after it.
     *
     * After every instrument executed earlier — or on the same day and effective no later — so
     * documents imported in any order read back in the order they were executed, and a tie keeps
     * the order they were attached in. The later instruments move up one, highest first, so the
     * unique `(contract_id, sequence)` index never sees two equal.
     *
     * @return array{int, array<string, array{from: int, to: int}>}
     */
    private function makeRoom(Contract $contract, TermDate $executed, ?TermDate $effective): array
    {
        /** @var Collection<int, ContractInstrument> $instruments */
        $instruments = ContractInstrument::query()->where('contract_id', $contract->getKey())->orderBy('sequence')->get();
        $timezone = $this->clock->timezone();
        $key = [$executed->value, ($effective ?? $executed)->value];
        $after = 0;

        foreach ($instruments as $instrument) {
            $executedOn = TermsSnapshot::executedDateOf($instrument, $timezone);
            $effectiveOn = TermsSnapshot::effectiveDateOf($instrument, $timezone) ?? $executedOn;
            $theirs = [$executedOn->value ?? '', $effectiveOn->value ?? ''];

            if ($theirs <= $key) {
                $after = max($after, $instrument->sequence);
            }
        }

        $position = $after + 1;
        $renumbered = [];

        foreach ($instruments->sortByDesc('sequence') as $instrument) {
            if ($instrument->sequence < $position) {
                continue;
            }

            ContractInstrument::query()->whereKey($instrument->getKey())->update(['sequence' => $instrument->sequence + 1]);
            $renumbered[$instrument->public_id] = ['from' => $instrument->sequence, 'to' => $instrument->sequence + 1];
        }

        return [$position, $renumbered];
    }

    private function verify(ImportRequest $request, StoredDocument $stored): SourceVerification
    {
        if ($request->sourceHash === null || $request->sourceHashAlgorithm === null) {
            return SourceVerification::Unverifiable;
        }

        $ours = $request->sourceHashAlgorithm === 'sha256'
            ? $stored->sha256
            : $this->digestOfStored($stored, $request->sourceHashAlgorithm);

        return hash_equals($ours, $request->sourceHash) ? SourceVerification::Matched : SourceVerification::Mismatched;
    }

    /**
     * The stored bytes digested with another algorithm, streamed from the store: nothing is
     * copied to disk, so a manifest of large documents leaves nothing behind. A read that ends
     * short of the recorded size fails loudly rather than comparing the digest of part of it.
     *
     * @throws RuntimeException
     */
    private function digestOfStored(StoredDocument $stored, string $algorithm): string
    {
        $stream = $this->documents->readStream($stored);
        $context = hash_init($algorithm);

        try {
            $read = hash_update_stream($context, $stream);
        } finally {
            fclose($stream);
        }

        if ($read !== $stored->bytes) {
            throw new RuntimeException(sprintf(
                'Imported document %s read back %d of its %d bytes; its %s digest was not compared.',
                $stored->sha256,
                $read,
                $stored->bytes,
                $algorithm,
            ));
        }

        return hash_final($context);
    }
}

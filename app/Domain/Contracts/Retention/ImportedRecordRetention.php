<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Retention;

use App\Domain\Contracts\Models\ImportedRecord;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\Exceptions\ArtifactStorageException;
use App\Domain\Evidence\Retention\RetentionPolicy;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * Retention for imported documents: the executed-documents window, counted from the contract's
 * end, and the contract's legal hold.
 *
 * An imported document has no envelope, so Evidence's sweep — which selects envelopes and asks
 * {@see ContractRetentionAnchors} about each — never sees one. This is the same rule applied to
 * the documents this module stores itself, with the same safety properties:
 *
 * - **Only with a configured window.** `esign.retention.executed_documents_days` unset (the
 *   default) means never, exactly as for envelopes.
 * - **Counted from the contract's end.** A record is a candidate only when its contract has
 *   `ended_at` — expired or terminated — earlier than the window plus the purge grace period. The
 *   envelope path soft-deletes first and removes bytes after the grace period; an imported record
 *   has no soft delete to undo, so the grace is added to the window instead and the bytes go in
 *   one step, at the point an envelope's would. A contract that has not ended keeps every
 *   imported document, however old, and a correction that clears `ended_at` keeps them again.
 * - **Never while held.** A legal hold on the contract covers every imported document in it.
 * - **Re-checked at the moment of removal**, under the contract's row lock, because the plan is
 *   printed to a human first and a hold or a correction can arrive in between.
 * - **Set membership, not ownership.** Keys are content-addressed per workspace, so two records
 *   can name one object, and so can an upload-first upload waiting to be imported. It is removed
 *   only when every record naming it is being purged or already was, and no upload that can
 *   still be used names it. (An import also checks the object is there before recording it.)
 * - **The row survives.** `bytes_purged_at` is set and the digest, source and importer stay: the
 *   document is destroyed, not the evidence that there was one.
 */
final readonly class ImportedRecordRetention
{
    public const PURGED = 'contracts.imported_document.purged';

    public function __construct(
        private ConnectionInterface $db,
        private ArtifactStore $store,
        private AuditRecorder $audit,
    ) {}

    /**
     * The records whose bytes would be removed now, and how many a hold keeps.
     *
     * @return array{cutoff: string|null, records: list<array{id: int, record: string, contract: string, ended_at: string, sha256: string, disk: string, path: string}>, held: int}
     */
    public function plan(RetentionPolicy $policy, ?CarbonImmutable $now = null): array
    {
        $cutoff = $this->cutoff($policy, $now ?? CarbonImmutable::now());

        if ($cutoff === null) {
            return ['cutoff' => null, 'records' => [], 'held' => 0];
        }

        $records = [];

        foreach ($this->ended($cutoff)->whereNull('contracts.legal_hold_at')->orderBy('contract_imported_records.id')->get() as $row) {
            $records[] = [
                'id' => (int) $row->id,
                'record' => (string) $row->public_id,
                'contract' => (string) $row->contract_public_id,
                'ended_at' => (string) $row->ended_at,
                'sha256' => (string) $row->sha256,
                'disk' => (string) $row->disk,
                'path' => (string) $row->path,
            ];
        }

        return [
            'cutoff' => $cutoff->toIso8601String(),
            'records' => $records,
            'held' => $this->ended($cutoff)->whereNotNull('contracts.legal_hold_at')->count(),
        ];
    }

    /**
     * Remove the bytes of the records the plan named that are still eligible.
     *
     * @param  array{cutoff: string|null, records: list<array{id: int, record: string, contract: string, ended_at: string, sha256: string, disk: string, path: string}>, held: int}  $plan
     * @return array{purged: int, objects_removed: int, shared_kept: int, skipped: int, failed: int}
     */
    public function purge(array $plan, RetentionPolicy $policy, AuditActor $actor, ?CarbonImmutable $now = null): array
    {
        $cutoff = $this->cutoff($policy, $now ?? CarbonImmutable::now());
        $result = ['purged' => 0, 'objects_removed' => 0, 'shared_kept' => 0, 'skipped' => 0, 'failed' => 0];

        if ($cutoff === null) {
            $result['skipped'] = count($plan['records']);

            return $result;
        }

        foreach ($plan['records'] as $planned) {
            $this->db->transaction(function () use ($planned, $cutoff, $actor, &$result): void {
                // The contract's row lock serializes this with a hold being placed and with the
                // status refresh moving `ended_at`.
                $still = $this->ended($cutoff)
                    ->whereNull('contracts.legal_hold_at')
                    ->where('contract_imported_records.id', $planned['id'])
                    ->lockForUpdate()
                    ->first();

                if ($still === null) {
                    $result['skipped']++;

                    return;
                }

                $sharedWithKept = $this->db->table('contract_imported_records')
                    ->where('disk', $planned['disk'])
                    ->where('path', $planned['path'])
                    ->where('id', '!=', $planned['id'])
                    ->whereNull('bytes_purged_at')
                    ->get(['id'])
                    ->pluck('id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->diff($this->ended($cutoff)
                        ->whereNull('contracts.legal_hold_at')
                        ->where('contract_imported_records.path', $planned['path'])
                        ->pluck('contract_imported_records.id')
                        ->map(static fn (mixed $id): int => (int) $id))
                    ->isNotEmpty();

                $removed = false;

                // An upload that received these bytes and can still be imported names the same
                // object; its import would otherwise record a document that is gone.
                $sharedWithKept = $sharedWithKept || $this->db->table('contract_import_uploads')
                    ->where('disk', $planned['disk'])
                    ->where('path', $planned['path'])
                    ->whereNotNull('uploaded_at')
                    ->whereNull('consumed_at')
                    ->where('expires_at', '>', CarbonImmutable::now()->toDateTimeString())
                    ->exists();

                if ($sharedWithKept) {
                    $result['shared_kept']++;
                } else {
                    try {
                        if ($this->store->exists($planned['disk'], $planned['path'])) {
                            $this->store->delete($planned['disk'], $planned['path']);
                            $removed = true;
                            $result['objects_removed']++;
                        }
                    } catch (ArtifactStorageException $failure) {
                        // Nothing is marked: the row still names the object, so a re-run tries again.
                        report($failure);
                        $result['failed']++;

                        return;
                    }
                }

                $record = ImportedRecord::query()->findOrFail($planned['id']);
                $record->bytes_purged_at = CarbonImmutable::now();
                $record->save();
                $result['purged']++;

                $this->audit->record($actor, self::PURGED, $record, [
                    'imported_record' => $record->public_id,
                    'contract' => $planned['contract'],
                    'contract_ended_at' => $planned['ended_at'],
                    'sha256' => $record->sha256,
                    'bytes' => $record->bytes,
                    'object_removed' => $removed,
                    'object_shared_with_a_kept_record' => $sharedWithKept,
                    'cutoff' => $cutoff->toIso8601String(),
                ]);
            });
        }

        return $result;
    }

    /**
     * Records with bytes, whose contract ended before the cutoff. Through the query builder, so no
     * model scope can hide a row.
     */
    private function ended(CarbonImmutable $cutoff): Builder
    {
        return $this->db->table('contract_imported_records')
            ->join('contract_instruments', 'contract_instruments.imported_record_id', '=', 'contract_imported_records.id')
            ->join('contracts', 'contracts.id', '=', 'contract_instruments.contract_id')
            ->whereNull('contract_imported_records.bytes_purged_at')
            ->whereNotNull('contracts.ended_at')
            ->where('contracts.ended_at', '<', $cutoff->toDateTimeString())
            ->select([
                'contract_imported_records.id',
                'contract_imported_records.public_id',
                'contract_imported_records.sha256',
                'contract_imported_records.disk',
                'contract_imported_records.path',
                'contracts.public_id as contract_public_id',
                'contracts.ended_at',
            ]);
    }

    /** The executed-documents cutoff moved back by the purge grace period; null when there is no window. */
    private function cutoff(RetentionPolicy $policy, CarbonImmutable $now): ?CarbonImmutable
    {
        return $policy->executedDocumentsCutoff($now)?->subDays($policy->purgeGraceDays);
    }
}

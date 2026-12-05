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
 * - **Re-checked at the moment of removal**, under the row locks of every contract whose records
 *   name the object (taken in id order), because the plan is printed to a human first and a hold
 *   or a correction can arrive in between.
 * - **Only the last reference removes the object.** Keys are content-addressed per workspace, so
 *   several records can name one object, and so can an upload-first upload waiting to be
 *   imported. A record whose own re-check passes is marked purged, but the object is deleted
 *   only when no other record still holds it; otherwise it stays (`shared_kept`) for the record
 *   that does, even one that is itself eligible, because its own re-check may still find a
 *   hold. The last record whose bytes a usable upload also names is not marked at all
 *   (`waiting_for_upload`): it stays eligible, so a later run removes the object once the upload
 *   has expired unused. (An import also checks the object is there before recording it.)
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
     * @return array{purged: int, objects_removed: int, shared_kept: int, waiting_for_upload: int, skipped: int, failed: int}
     */
    public function purge(array $plan, RetentionPolicy $policy, AuditActor $actor, ?CarbonImmutable $now = null): array
    {
        $cutoff = $this->cutoff($policy, $now ?? CarbonImmutable::now());
        $result = ['purged' => 0, 'objects_removed' => 0, 'shared_kept' => 0, 'waiting_for_upload' => 0, 'skipped' => 0, 'failed' => 0];

        if ($cutoff === null) {
            $result['skipped'] = count($plan['records']);

            return $result;
        }

        foreach ($plan['records'] as $planned) {
            $this->db->transaction(function () use ($planned, $cutoff, $actor, &$result): void {
                // Every contract with a record naming this object, locked in id order. That
                // serializes this with a hold being placed on, or a correction moving `ended_at`
                // of, any of them — so the "last reference" decision below cannot be overtaken.
                $this->lockContractsNaming($planned['disk'], $planned['path']);

                // Locking reads from here on: they see the latest committed rows, not a snapshot
                // taken before the locks were granted.
                $still = $this->ended($cutoff)
                    ->whereNull('contracts.legal_hold_at')
                    ->where('contract_imported_records.id', $planned['id'])
                    ->lockForUpdate()
                    ->first();

                if ($still === null) {
                    $result['skipped']++;

                    return;
                }

                // Uploads first. An import that has claimed an upload holds that row locked until
                // it commits, so this locking read waits for it; the records read after it then
                // sees the committed record. In the other order the records read could miss a
                // record committed while the uploads read was waiting.
                $uploadPending = $this->db->table('contract_import_uploads')
                    ->where('disk', $planned['disk'])
                    ->where('path', $planned['path'])
                    ->whereNotNull('uploaded_at')
                    ->whereNull('consumed_at')
                    ->where('expires_at', '>', CarbonImmutable::now()->toDateTimeString())
                    ->sharedLock()
                    ->first(['id']) !== null;

                // Any other record still holding these bytes — eligible or not, since its own
                // re-check may yet refuse — keeps the object. Only the last reference to go
                // removes it, and that record is still unpurged, so a later run considers it.
                $keptFor = $this->db->table('contract_imported_records')
                    ->where('disk', $planned['disk'])
                    ->where('path', $planned['path'])
                    ->where('id', '!=', $planned['id'])
                    ->whereNull('bytes_purged_at')
                    ->sharedLock()
                    ->first(['id']) !== null;

                // The last record, with only an upload not yet imported naming the same bytes:
                // left as it is. Marking it would leave no unpurged record to reconsider the
                // object, so if the upload then expired unused, nothing would ever remove it.
                // Unmarked, the next run plans it again and removes the object once the upload
                // has expired, or marks it once the upload became a record of its own.
                if (! $keptFor && $uploadPending) {
                    $result['waiting_for_upload']++;

                    return;
                }

                $removed = false;

                if ($keptFor) {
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

                // Marked either way: this record's document is gone as far as anyone reading it is
                // concerned, even while the object stays for another reference.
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
                    'object_kept_for_another_reference' => $keptFor,
                    'cutoff' => $cutoff->toIso8601String(),
                ]);
            });
        }

        return $result;
    }

    /**
     * Lock, in id order, every contract that has a record naming this object.
     */
    private function lockContractsNaming(string $disk, string $path): void
    {
        $contractIds = $this->db->table('contract_imported_records')
            ->join('contract_instruments', 'contract_instruments.imported_record_id', '=', 'contract_imported_records.id')
            ->where('contract_imported_records.disk', $disk)
            ->where('contract_imported_records.path', $path)
            ->pluck('contract_instruments.contract_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $this->db->table('contracts')->whereIn('id', $contractIds)->orderBy('id')->lockForUpdate()->get(['id']);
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

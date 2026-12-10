<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use App\Domain\Contracts\Retention\ImportedRecordRetention;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\Exceptions\ArtifactStorageException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Removes upload-first uploads that were never imported, once they have been expired for the
 * grace period: the row, and the stored file when nothing else still needs it.
 *
 * An upload is usable by one import for {@see ImportedDocuments::UPLOAD_USABLE_HOURS} hours. One
 * that was never used is scratch: it names no agreement, and nothing can import it any more,
 * because {@see ImportedDocuments::consume()} re-checks the expiry in the import's own
 * transaction. Without this, every abandoned upload kept its row and its bytes forever.
 *
 * ## What is never removed
 *
 * - **A used upload.** Its bytes are the imported record's, kept and purged by that record's
 *   retention, and the record names the upload by its id.
 * - **An upload that has not been expired for the grace period**
 *   (`esign.contracts.unused_upload_grace_days`, default {@see DEFAULT_GRACE_DAYS}).
 * - **An object something else still names.** Upload keys are content-addressed per workspace,
 *   the same keys imported records use, so the bytes of an abandoned upload can also be the bytes
 *   of an imported document, or of another upload still waiting to be imported. The object is
 *   deleted only when neither exists; the row goes either way.
 *
 * ## Racing an import
 *
 * Each upload is decided in its own transaction holding its row lock, and the row is deleted with
 * a `WHERE` that repeats the test (unused, expired before the cutoff). An import that claimed the
 * upload holds that same row until it commits, so this waits for it and then sees it used; on
 * SQLite, where `lockForUpdate()` compiles to nothing, the conditional delete is the guard. The
 * reads of other uploads and of imported records naming the same object are taken in the order
 * {@see ImportedRecordRetention} uses — uploads, then records —
 * so a record committed by an import that was holding another upload's row is seen.
 *
 * A new reference can reuse an object just before it is removed, because the bytes are stored
 * before the row naming them exists. Both writers of such a reference put the bytes back once
 * their row names the object ({@see ImportedDocuments::ensureStored()}): an inline import once
 * its record exists, and an upload's PUT ({@see ImportedDocuments::receive()}) once the upload
 * row has its path. The row's write waits for the locking reads above, so it lands either before
 * them, and the object is kept, or after this transaction has committed, and the bytes are put
 * back. An import from an upload also checks the object is still there before recording it, so
 * the worst a lost race costs is a refused import asking for the file again — never a record
 * without its document.
 *
 * Idempotent: a second run finds nothing, and a failed delete leaves the row naming the object
 * for the next run to try again.
 */
final readonly class UnusedUploadPruner
{
    public const DEFAULT_GRACE_DAYS = 7;

    public function __construct(
        private ConnectionInterface $db,
        private ArtifactStore $store,
        private Repository $config,
    ) {}

    public function graceDays(): int
    {
        return max(0, (int) $this->config->get('esign.contracts.unused_upload_grace_days', self::DEFAULT_GRACE_DAYS));
    }

    /** An unused upload that expired before this moment is removed. */
    public function cutoff(?CarbonImmutable $now = null): CarbonImmutable
    {
        return ($now ?? CarbonImmutable::now())->subDays($this->graceDays());
    }

    /** How many uploads a run would remove now. */
    public function count(?CarbonImmutable $now = null): int
    {
        return $this->candidates($this->cutoff($now))->count();
    }

    /**
     * @return array{uploads_removed: int, objects_removed: int, objects_kept: int, skipped: int, failed: int}
     */
    public function prune(?CarbonImmutable $now = null, int $chunk = 500): array
    {
        $now ??= CarbonImmutable::now();
        $cutoff = $this->cutoff($now);
        $result = ['uploads_removed' => 0, 'objects_removed' => 0, 'objects_kept' => 0, 'skipped' => 0, 'failed' => 0];
        $after = 0;

        while (true) {
            $ids = $this->candidates($cutoff)
                ->where('id', '>', $after)
                ->orderBy('id')
                ->limit(max(1, $chunk))
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();

            if ($ids === []) {
                break;
            }

            foreach ($ids as $id) {
                $after = $id;

                try {
                    $outcome = $this->db->transaction(fn (): string => $this->pruneOne($id, $cutoff, $now));
                } catch (Throwable $failure) {
                    report($failure);
                    $outcome = 'failed';
                }

                if (str_starts_with($outcome, 'removed')) {
                    $result['uploads_removed']++;
                }

                match ($outcome) {
                    'removed_with_object' => $result['objects_removed']++,
                    'removed_object_kept' => $result['objects_kept']++,
                    'skipped' => $result['skipped']++,
                    'failed' => $result['failed']++,
                    default => null,
                };
            }
        }

        if ($result !== ['uploads_removed' => 0, 'objects_removed' => 0, 'objects_kept' => 0, 'skipped' => 0, 'failed' => 0]) {
            Log::info('Pruned contract import uploads that were never used.', $result + [
                'expired_before' => $cutoff->toIso8601String(),
                'grace_days' => $this->graceDays(),
            ]);
        }

        return $result;
    }

    /**
     * One upload, inside a transaction. A file that cannot be deleted throws, so the row's delete
     * rolls back with it and the next run tries again.
     *
     * @return 'removed'|'removed_with_object'|'removed_object_kept'|'skipped'
     *
     * @throws ArtifactStorageException
     */
    private function pruneOne(int $id, CarbonImmutable $cutoff, CarbonImmutable $now): string
    {
        // Locking read: waits for an import that has claimed this upload and is still running,
        // and then sees it used.
        $upload = $this->candidates($cutoff)->where('id', $id)->lockForUpdate()->first(['id', 'disk', 'path']);

        if ($upload === null) {
            return 'skipped';
        }

        // The row first, with the test repeated in its WHERE, and the file only once it is gone:
        // on SQLite, where `lockForUpdate()` compiles to nothing, this write is what an import
        // claiming the upload in between runs into, and it must lose before any bytes are touched.
        if ($this->candidates($cutoff)->where('id', $id)->delete() !== 1) {
            return 'skipped';
        }

        if ($upload->disk === null || $upload->path === null) {
            return 'removed';
        }

        $disk = (string) $upload->disk;
        $path = (string) $upload->path;

        if ($this->stillNamed($id, $disk, $path, $now)) {
            return 'removed_object_kept';
        }

        if (! $this->store->exists($disk, $path)) {
            return 'removed';
        }

        $this->store->delete($disk, $path);

        return 'removed_with_object';
    }

    /**
     * Whether anything other than this upload still needs the object: an upload that can still be
     * imported, or an imported record whose bytes retention has not removed.
     */
    private function stillNamed(int $id, string $disk, string $path, CarbonImmutable $now): bool
    {
        // Uploads first, then records, as retention reads them: an import that claimed another
        // upload holds its row until it commits, so this read waits for it and the records read
        // after it then sees the record that import wrote.
        $usableUpload = $this->db->table('contract_import_uploads')
            ->where('disk', $disk)
            ->where('path', $path)
            ->where('id', '!=', $id)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', $now->toDateTimeString())
            ->sharedLock()
            ->first(['id']) !== null;

        if ($usableUpload) {
            return true;
        }

        return $this->db->table('contract_imported_records')
            ->where('disk', $disk)
            ->where('path', $path)
            ->whereNull('bytes_purged_at')
            ->sharedLock()
            ->first(['id']) !== null;
    }

    /**
     * Uploads never used that expired before the cutoff. Through the query builder, so no model
     * scope can change what is selected.
     */
    private function candidates(CarbonImmutable $cutoff): Builder
    {
        return $this->db->table('contract_import_uploads')
            ->whereNull('consumed_at')
            ->where('expires_at', '<', $cutoff->toDateTimeString());
    }
}

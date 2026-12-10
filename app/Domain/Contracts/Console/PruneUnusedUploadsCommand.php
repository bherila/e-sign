<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Console;

use App\Domain\Contracts\Import\UnusedUploadPruner;
use App\Domain\Evidence\Retention\RestoreDrill;
use Illuminate\Console\Command;

/**
 * Removes upload-first contract import uploads that were never used, once they have been expired
 * for the grace period (docs/contracts/README.md, "Upload-first and manifests").
 *
 * Scheduled daily in routes/console.php. An unused upload is scratch, not evidence: it names no
 * agreement and can no longer be imported. The file goes with the row unless an imported document
 * or an upload still waiting to be imported names the same bytes. `--dry-run` only counts.
 */
final class PruneUnusedUploadsCommand extends Command
{
    protected $signature = 'esign:contracts:prune-uploads
        {--dry-run : Count the uploads that would be removed, and remove nothing}
        {--chunk=500 : Uploads read per batch}';

    protected $description = 'Remove contract import uploads that expired without being imported';

    public function handle(UnusedUploadPruner $pruner, RestoreDrill $drill): int
    {
        // A restored copy is checked against its backup, objects included; this would remove some.
        // Scheduled, so it skips rather than fails.
        if ($drill->isActive()) {
            $this->warn('Restore drill: unused contract import uploads are not pruned in a restored copy.');

            return self::SUCCESS;
        }

        $chunk = (int) $this->option('chunk');

        if ($chunk < 1) {
            $this->error('--chunk must be a positive whole number.');

            return self::INVALID;
        }

        $cutoff = $pruner->cutoff();

        if ($this->option('dry-run')) {
            $this->info(sprintf(
                '%d unused upload(s) expired before %s (%d day(s) of grace) and would be removed.',
                $pruner->count(),
                $cutoff->toIso8601String(),
                $pruner->graceDays(),
            ));

            return self::SUCCESS;
        }

        $result = $pruner->prune(null, $chunk);

        $this->info(sprintf(
            'Removed %d unused upload(s) that expired before %s: %d file(s) deleted, %d file(s) kept because an '
            .'imported document or an upload still waiting to be imported names the same bytes. '
            .'%d skipped after a re-check, %d could not be removed.',
            $result['uploads_removed'],
            $cutoff->toIso8601String(),
            $result['objects_removed'],
            $result['objects_kept'],
            $result['skipped'],
            $result['failed'],
        ));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}

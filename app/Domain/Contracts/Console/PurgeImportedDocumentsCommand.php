<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Console;

use App\Domain\Contracts\Retention\ImportedRecordRetention;
use App\Domain\Evidence\Retention\RestoreDrill;
use App\Domain\Evidence\Retention\RetentionPolicy;
use App\Domain\Identity\Audit\AuditActor;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;

/**
 * Removes the bytes of imported documents whose contract ended longer ago than the
 * executed-documents window plus the purge grace period, unless the contract is held.
 *
 * The imported-document counterpart of `esign:retention:run` and `esign:retention:purge-blobs`
 * for envelopes (docs/contracts/README.md, "Retention and legal hold"). Reports by default;
 * `--apply` removes. Nothing happens without `esign.retention.executed_documents_days`.
 */
final class PurgeImportedDocumentsCommand extends Command
{
    protected $signature = 'esign:contracts:purge-imported
        {--apply : Remove the bytes listed. Without it, the command only reports.}';

    protected $description = 'Remove imported documents of contracts that ended beyond the retention window';

    public function handle(ImportedRecordRetention $retention, Repository $config, RestoreDrill $drill): int
    {
        $drill->assertNotDrilling('to purge imported documents');

        $policy = RetentionPolicy::fromConfig($config);
        $plan = $retention->plan($policy);

        if ($plan['cutoff'] === null) {
            $this->info('No executed-documents window is configured (esign.retention.executed_documents_days), so nothing is removed.');

            return self::SUCCESS;
        }

        $this->line(sprintf('Contracts that ended before %s are past the window and the grace period.', $plan['cutoff']));

        if ($plan['held'] > 0) {
            $this->warn(sprintf('%d imported document(s) are kept because their contract is under legal hold.', $plan['held']));
        }

        $this->line(sprintf('%d imported document(s) eligible.', count($plan['records'])));

        foreach ($plan['records'] as $record) {
            $this->line(sprintf('  contract %s: imported record %s %s', $record['contract'], $record['record'], substr($record['sha256'], 0, 12)));
        }

        if (! $this->option('apply')) {
            $this->comment('Report only. Run with --apply to remove them.');

            return self::SUCCESS;
        }

        $result = $retention->purge($plan, $policy, AuditActor::console('esign:contracts:purge-imported'));

        $this->info(sprintf(
            'Purged %d record(s): %d object(s) removed, %d kept because another record still holds the same bytes. '
            .'%d left for a later run while an upload not yet imported names the same bytes. '
            .'%d skipped after a re-check, %d could not be removed.',
            $result['purged'],
            $result['objects_removed'],
            $result['shared_kept'],
            $result['waiting_for_upload'],
            $result['skipped'],
            $result['failed'],
        ));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}

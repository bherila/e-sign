<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention\Console;

use App\Domain\Evidence\Retention\BlobPurger;
use App\Domain\Evidence\Retention\RestoreDrill;
use App\Domain\Evidence\Retention\RetentionPolicy;
use App\Domain\Identity\Audit\AuditActor;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Contracts\Config\Repository;

/**
 * The second pass: removes the bytes of envelopes that retention soft-deleted long enough
 * ago.
 *
 * Run it on a schedule *after* `esign:retention:run`, or by hand. Splitting the two is what
 * makes an executed-document retention policy survivable: the first pass is reversible for
 * `purge_grace_days`, and this is the pass that is not.
 *
 * It selects nothing by prefix and nothing by age of an object. The only thing that makes an
 * object eligible is an `envelopes` row with `deleted_at` older than the grace period, and
 * every candidate is re-checked for a legal hold at the moment it runs — the grace period is
 * long enough for a preservation notice to arrive during it, which is the point. The re-check
 * and the decision are made under the envelope's row lock, and recorded before anything is
 * deleted; see {@see BlobPurger}.
 */
final class PurgeRetainedBlobsCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'esign:retention:purge-blobs
        {--dry-run : Report which objects would be removed and stop}
        {--force : Skip the confirmation prompt in production}';

    protected $description = 'Remove the artifact objects of envelopes retention soft-deleted beyond the grace period';

    public function handle(BlobPurger $purger, Repository $config, RestoreDrill $drill): int
    {
        // A restore drill is a full copy of production: the same envelopes, the same
        // `deleted_at` values, the same held agreements. Running a destructive retention pass
        // against one destroys whatever bucket the copied `.env` names, and `ConfirmableTrait`
        // does not prompt because the drill runbook sets `APP_ENV=drill`
        // (docs/security/review-2026-09.md finding B-8). Outbound paths already refuse on this
        // flag at both ends; deletion is at least as irreversible as a mailshot.
        $drill->assertNotDrilling('to purge retained blobs');

        $policy = RetentionPolicy::fromConfig($config);
        $planned = $purger->plan($policy);

        $this->line(sprintf(
            'Envelopes soft-deleted more than %d day(s) ago are eligible for object removal.',
            $policy->purgeGraceDays,
        ));

        // A decided entry is neither held nor retained in the plan: an earlier run committed to
        // destroying it and stopped part-way, and this run finishes it.
        $eligible = array_values(array_filter(
            $planned,
            static fn (array $entry): bool => ! $entry['held'] && $entry['retained'] === null,
        ));
        $resuming = array_values(array_filter(
            $planned,
            static fn (array $entry): bool => $entry['decided_at'] !== null,
        ));
        $held = count(array_filter($planned, static fn (array $entry): bool => $entry['held']));
        $retained = array_values(array_filter(
            $planned,
            static fn (array $entry): bool => ! $entry['held'] && $entry['retained'] !== null,
        ));
        $objects = array_sum(array_map(static fn (array $entry): int => count($entry['objects']), $eligible));

        if ($held > 0) {
            $this->warn(sprintf(
                '%d soft-deleted envelope(s) are under legal hold and their bytes will not be removed.',
                $held,
            ));
        }

        foreach ($retained as $entry) {
            $this->warn(sprintf(
                'Envelope %s is kept: %s.',
                $entry['envelope'],
                $entry['retained'],
            ));
        }

        foreach ($resuming as $entry) {
            $this->warn(sprintf(
                'Envelope %s: destruction was decided at %s by a run that did not finish; it is resumed, '
                .'whatever has happened to the envelope since.',
                $entry['envelope'],
                $entry['decided_at'],
            ));
        }

        $this->line(sprintf('%d envelope(s), %d object(s) eligible.', count($eligible), $objects));

        foreach ($eligible as $entry) {
            foreach ($entry['objects'] as $object) {
                $this->line(sprintf(
                    '  envelope %s: %s %s',
                    $entry['envelope'],
                    $object['kind'],
                    substr($object['sha256'], 0, 12),
                ));
            }
        }

        if ($this->option('dry-run')) {
            $this->comment('Dry run. Nothing was removed.');

            return self::SUCCESS;
        }

        if ($eligible === []) {
            return self::SUCCESS;
        }

        if (! $this->confirmToProceed('Purging removes the bytes of the agreements listed above permanently')) {
            return self::FAILURE;
        }

        $result = $purger->purge($planned, AuditActor::console('esign:retention:purge-blobs'));

        $this->info(sprintf(
            'Removed %d object(s) across %d envelope(s). %d were already gone, %d could not be removed, '
            .'%d envelope(s) were skipped for a legal hold and %d because a contract keeps them.',
            $result['purged'],
            $result['envelopes'],
            $result['already_gone'],
            $result['failed'],
            $result['held_skipped'],
            $result['retained_skipped'],
        ));

        if ($result['failed'] > 0) {
            $this->warn(
                'Some objects could not be removed. Their rows still name them, so re-running will try '
                .'again; nothing has been lost.'
            );
        }

        return self::SUCCESS;
    }
}

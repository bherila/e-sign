<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention\Console;

use App\Domain\Evidence\Retention\ArtifactIntegrityVerifier;
use App\Domain\Evidence\Retention\ArtifactVerificationRun;
use App\Domain\Evidence\Retention\BackupManifest;
use App\Domain\Evidence\Retention\Exceptions\RetentionRefused;
use App\Domain\Evidence\Retention\Inventory\PublishedArtifactRule;
use App\Domain\Evidence\Retention\Inventory\RetainedObjectClass;
use App\Domain\Evidence\Retention\Inventory\RetainedObjectClassResult;
use App\Domain\Evidence\Retention\Inventory\RetainedObjectVerifier;
use App\Domain\Evidence\Retention\Inventory\RetentionExemption;
use App\Domain\Evidence\Retention\RestoreDrill;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;

/**
 * Checks that a restored copy is actually the instance that was backed up.
 *
 * ## It refuses to run anywhere else
 *
 * `ESIGN_RESTORE_DRILL=1` and `APP_ENV != production`, both required, checked before it
 * touches anything. The first is what also stops the restored copy sending mail and
 * webhooks to the addresses and endpoints it inherited; the second is what stops the drill
 * being pointed at the instance serving traffic by a mistyped host. Neither is sufficient
 * alone — a variable can be set anywhere, and every staging instance satisfies the second —
 * so the command asks for both. See {@see RestoreDrill}.
 *
 * ## The three parts of the check
 *
 * **The manifest** says the database restored completely: a row count per table, compared
 * against what was there when the dump was taken, plus a digest total over the published
 * artifacts. It catches the dump that was truncated, the table that was excluded, and the
 * import that ran out of disk at 90%.
 *
 * **The retained-object inventory** says the object store restored too, for every class of
 * object this application keeps ({@see RetainedObjectClass}): original uploads, document
 * revisions, template documents, envelope documents, imported contract files, pending import
 * uploads and workspace logos. Each reference is read back and re-hashed against the digest
 * its row recorded. Material removed on purpose is skipped under an explicit, counted
 * exemption ({@see RetentionExemption}), never silently. A database that agrees with itself
 * while its documents are missing is the failure mode a count comparison cannot see, and it
 * is the likelier of the two — the database and the bucket are backed up by different
 * mechanisms on different schedules.
 *
 * **The artifact integrity verification** does the same for published artifacts and also
 * re-validates each seal. It reads every published artifact whose purge has not been decided,
 * a soft-deleted or held envelope's included ({@see PublishedArtifactRule}): soft deletion is
 * reversible and is never proof that missing bytes are expected. Its exemptions are reported on
 * its class line like every other class's.
 *
 * All must pass, and the report is per class, so a failure names which kind of object did
 * not come back. The exit status is non-zero if either does not, so the drill can be a step
 * in a script rather than something somebody reads.
 */
final class VerifyRestoreCommand extends Command
{
    protected $signature = 'esign:restore:verify
        {--manifest= : The manifest written by esign:backup:manifest. Defaults to esign.retention.manifest_path.}
        {--skip-artifacts : Compare the manifest only, without re-reading any stored object}';

    protected $description = 'Assert a restored copy matches its backup manifest and its artifacts still verify';

    public function handle(
        RestoreDrill $drill,
        BackupManifest $manifests,
        ArtifactIntegrityVerifier $verifier,
        RetainedObjectVerifier $objects,
        Repository $config,
    ): int {
        try {
            $drill->assertDrilling();
        } catch (RetentionRefused $refusal) {
            $this->error($refusal->getMessage());

            return self::FAILURE;
        }

        $path = $this->resolvePath($config);

        try {
            $manifest = $manifests->read($path);
        } catch (RetentionRefused $refusal) {
            $this->error($refusal->getMessage());

            return self::FAILURE;
        }

        $this->info('Restore drill against '.$path.', taken '.(string) ($manifest['generated_at'] ?? 'at an unrecorded time').'.');
        $this->comment('Mail and webhook delivery are refusing to send while ESIGN_RESTORE_DRILL is set.');
        $this->newLine();

        $differences = $manifests->differencesFrom($manifest);

        foreach ($differences as $difference) {
            $this->error($difference);
        }

        if ($differences === []) {
            $this->info('Every non-volatile table and the artifact digest total match the manifest.');
        }

        if ($this->option('skip-artifacts')) {
            $this->warn(
                'Skipped re-reading the stored objects. The database matches the manifest; whether the '
                .'documents behind it survived has not been checked.'
            );

            return $differences === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->newLine();
        $this->line('Retained objects, by class:');
        $classes = $objects->verify();
        $failedClasses = [];

        foreach ($classes as $result) {
            $this->reportClass($result);

            if (! $result->passed()) {
                $failedClasses[] = $result->class->value;
            }
        }

        // Imported contract documents are already re-read by the inventory, as their own class.
        $run = $verifier->verify(storedDocuments: false);

        // The published-artifact class is read by the artifact verifier rather than the inventory
        // verifier, so its line is written here, in the same shape, exemptions included.
        $line = sprintf(
            '  %-24s %d checked: %d missing or unreadable, %d digest mismatch(es), %d invalid seal(s), '
            .'%d unresolvable seal key(s); %d of them of soft-deleted envelopes with no purge decided; exempt: %s',
            RetainedObjectClass::PublishedArtifact->value,
            $run->artifacts_checked,
            $run->missing_objects,
            $run->digest_mismatches,
            $run->invalid_signatures,
            $run->unresolvable_keys,
            $run->softDeletedChecked,
            $run->exemptionSummary(),
        );

        if ($run->problemCount() === 0) {
            $this->line($line);
        } else {
            $this->error($line.' — FAILED ('.RetainedObjectClass::PublishedArtifact->label().')');
        }

        foreach ($run->findings ?? [] as $finding) {
            $this->error('    '.ArtifactVerificationRun::describeFinding($finding));
        }

        if ($run->problemCount() > count($run->findings ?? [])) {
            $this->error(sprintf('    … and %d more in this class.', $run->problemCount() - count($run->findings ?? [])));
        }

        if ($run->hasSoftDeletedFinding()) {
            $this->warn(ArtifactVerificationRun::SOFT_DELETED_FINDING_ADVICE);
        }

        if ($run->problemCount() > 0) {
            $failedClasses[] = RetainedObjectClass::PublishedArtifact->value;
        }

        if ($failedClasses !== []) {
            $this->error('Object classes that did not restore intact: '.implode(', ', $failedClasses).'.');
        }

        if ($differences !== [] || $failedClasses !== []) {
            $this->error('The restore is not verified. This backup could not be used to serve the agreements it holds.');

            return self::FAILURE;
        }

        $this->info(
            'Restore verified: the database matches the manifest, every retained object reads back with '
            .'its recorded digest, and every published artifact whose purge has not been decided reads back '
            .'intact.'
        );

        $exempt = array_sum($run->exemptions);
        foreach ($classes as $result) {
            $exempt += $result->exemptCount();
        }

        if ($exempt > 0) {
            $this->comment(sprintf(
                '%d reference(s) were not read because the database records their bytes as removed on purpose '
                .'(see the exemptions above). Those are not verified by this drill.',
                $exempt,
            ));
        }

        return self::SUCCESS;
    }

    private function reportClass(RetainedObjectClassResult $result): void
    {
        $exempt = [];
        foreach ($result->exempt as $reason => $count) {
            $exemption = RetentionExemption::tryFrom($reason);
            $exempt[] = sprintf('%d %s', $count, $exemption?->describe() ?? $reason);
        }

        $line = sprintf(
            '  %-24s %d checked: %d missing, %d unreadable, %d digest mismatch(es)%s',
            $result->class->value,
            $result->checked,
            $result->missing,
            $result->unreadable,
            $result->digestMismatches,
            $exempt === [] ? '' : '; exempt: '.implode(', ', $exempt),
        );

        if ($result->passed()) {
            $this->line($line);

            return;
        }

        $this->error($line.' — FAILED ('.$result->class->label().')');

        foreach ($result->findings as $finding) {
            $this->error(sprintf(
                '    %s %s%s: %s',
                $result->class->value,
                $finding['reference'],
                $finding['workspace'] === null ? '' : ' in workspace '.$finding['workspace'],
                $finding['detail'],
            ));
        }

        $shown = count($result->findings);
        if ($result->problemCount() > $shown) {
            $this->error(sprintf('    … and %d more in this class.', $result->problemCount() - $shown));
        }
    }

    private function resolvePath(Repository $config): string
    {
        $path = $this->option('manifest') === null
            ? (string) $config->get('esign.retention.manifest_path', 'storage/app/backups/manifest.json')
            : (string) $this->option('manifest');

        return str_starts_with($path, '/') ? $path : base_path($path);
    }
}

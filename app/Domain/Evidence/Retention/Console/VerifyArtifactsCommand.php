<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention\Console;

use App\Domain\Evidence\Finalization\Artifacts\ArtifactStorageKey;
use App\Domain\Evidence\Retention\ArtifactIntegrityVerifier;
use App\Domain\Evidence\Retention\ArtifactVerificationRun;
use App\Domain\Evidence\Retention\Inventory\PublishedArtifactRule;
use App\Domain\Identity\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Re-reads every published artifact, recomputes its SHA-256, and re-validates the executed
 * PDFs; and re-reads every imported contract document whose bytes are kept, checking it still
 * hashes to its recorded SHA-256.
 *
 * Output is shaped for a scheduled job: one line per problem, a summary, and a non-zero exit
 * status the moment anything did not match. `routes/console.php` runs it weekly, and the
 * `artifact_integrity` readiness probe reads the row it records rather than doing the work
 * itself — re-hashing every artifact is minutes of I/O and does not belong on an HTTP
 * endpoint.
 *
 * A non-zero exit on a mismatch is the whole contract. A verification that reported a
 * corrupted artifact and exited 0 would be worse than not running: cron would swallow it,
 * and the digest that no longer matches is the one thing this application promises.
 *
 * Which artifacts are read is {@see PublishedArtifactRule}: every published artifact whose
 * purge has not been decided, a soft-deleted or held envelope's included. The ones it skips are
 * counted by reason on the summary line, and a finding on a soft-deleted envelope says so.
 *
 * `--key-id` is the rotation drill's question: after retiring a key, run it against the
 * retired id and the documents sealed under that key are checked against *its* certificate,
 * not the one now in force. An unfiltered run covers every generation the same way; the
 * filter exists so an operator can ask about one of them and get an answer scoped to it,
 * recorded on the run row as such.
 */
final class VerifyArtifactsCommand extends Command
{
    protected $signature = 'esign:artifacts:verify
        {--workspace= : Restrict to one workspace, by public id}
        {--since= : Only artifacts published (and contract documents imported) at or after this date/time (e.g. 2026-01-01, -30 days)}
        {--key-id= : Only artifacts sealed under this seal key id (imported contract documents are skipped)}';

    protected $description = 'Re-read every published artifact and imported contract document and check its digest (and seal) still match the row';

    public function handle(ArtifactIntegrityVerifier $verifier): int
    {
        $workspace = $this->option('workspace') === null ? null : (string) $this->option('workspace');

        if ($workspace !== null && Workspace::query()->where('public_id', $workspace)->doesntExist()) {
            $this->error('No workspace with public id '.$workspace.'.');

            return self::INVALID;
        }

        $since = null;

        if ($this->option('since') !== null) {
            try {
                $since = CarbonImmutable::parse((string) $this->option('since'));
            } catch (Throwable) {
                $this->error('--since could not be read as a date or time.');

                return self::INVALID;
            }
        }

        $keyId = $this->option('key-id') === null ? null : (string) $this->option('key-id');

        $importedDocuments = 0;
        $run = $verifier->verify(
            $workspace,
            $since,
            static function (string $id, string $kind) use (&$importedDocuments): void {
                if ($kind === ArtifactStorageKey::IMPORTED_KIND) {
                    $importedDocuments++;
                }
            },
            sealKeyId: $keyId,
        );

        foreach ($run->findings ?? [] as $finding) {
            $this->error(ArtifactVerificationRun::describeFinding($finding));
        }

        $this->line(sprintf(
            '%d artifact(s) checked%s%s: %d digest mismatch(es), %d missing or unreadable object(s), '
            .'%d invalid seal(s), %d unresolvable seal key(s).',
            $run->artifacts_checked,
            $keyId === null ? '' : ' sealed under key id '.$keyId,
            $importedDocuments === 0 ? '' : sprintf(', %d of them imported contract document(s)', $importedDocuments),
            $run->digest_mismatches,
            $run->missing_objects,
            $run->invalid_signatures,
            $run->unresolvable_keys,
        ));

        $this->line(sprintf(
            '%d of them belong to soft-deleted envelopes with no purge decided (still retained, so checked). '
            .'Exempt, not read: %s.',
            $run->softDeletedChecked,
            $run->exemptionSummary(),
        ));

        if ($run->hasSoftDeletedFinding()) {
            $this->warn(ArtifactVerificationRun::SOFT_DELETED_FINDING_ADVICE);
        }

        if ($run->unresolvable_keys > 0) {
            $this->warn(
                'An unresolvable seal key means the bytes are intact and this deployment can no longer '
                .'say which material sealed them. Add the retired certificate to ESIGN_SEAL_RETIRED_KEYS; '
                .'the retired private key is not needed and must not be restored. See '
                .'docs/operations/seal-key-management.md.'
            );
        }

        if ($run->problemCount() > count($run->findings ?? [])) {
            $this->warn(sprintf(
                'Only the first %d finding(s) were recorded on the run row; the counts above are complete.',
                ArtifactIntegrityVerifier::MAX_FINDINGS,
            ));
        }

        if ($run->problemCount() > 0) {
            $this->error('Artifact integrity verification failed. Run '.$run->public_id.'.');

            return self::FAILURE;
        }

        $this->info(
            'Every published artifact whose purge has not been decided still matches its recorded digest '
            .'and verifies against the certificate for the seal key it records, and every imported contract '
            .'document whose bytes are kept still matches its recorded digest. Run '.$run->public_id.'.'
        );

        return self::SUCCESS;
    }
}

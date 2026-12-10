<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention;

use App\Domain\Evidence\Contracts\ArtifactValidator;
use App\Domain\Evidence\Contracts\RetentionAnchors;
use App\Domain\Evidence\Contracts\VerifiableDocuments;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\Exceptions\ArtifactStorageException;
use App\Domain\Evidence\Retention\Inventory\PublishedArtifactRule;
use App\Domain\Evidence\Sealing\Exceptions\SealingException;
use App\Domain\Evidence\Sealing\SealCertificateDirectory;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * Re-reads every published artifact and checks it is still the artifact the row describes.
 *
 * ## What it proves, and what it does not
 *
 * It proves that the bytes currently retrievable through the storage adapter hash to the
 * SHA-256 recorded when they were published, and that an executed PDF still carries a seal
 * that validates over those bytes. That is the check that catches silent corruption, a
 * half-restored backup, a truncated write, and an object replaced out of band.
 *
 * It is **not** independent assurance about the seal itself: `ArtifactValidator` shares a
 * library with the sealer, so it cannot find a fault common to both directions. That is
 * what `scripts/validate-seal.sh` and the external validators in CI are for. What this adds
 * over the read-back check at publication time is *elapsed time* — publication proved the
 * bytes were durable that day, and this proves they still are.
 *
 * ## Verification survives a key rotation, because it never asks the active configuration
 *
 * A sealed artifact is checked against the certificate for the `seal_key_id` **the artifact
 * itself recorded**, resolved through {@see SealCertificateDirectory}. The active seal
 * configuration is not consulted and is not relevant: after a rotation, most published
 * artifacts were sealed by a key that no longer signs anything, and their private key should
 * already have been destroyed. Verification needs neither.
 *
 * Three things are then checked, and they fail differently on purpose:
 *
 *  - the recorded key id resolves to a certificate here at all — if it does not, this
 *    deployment is holding a document it cannot attribute, which is an evidence gap
 *    (`unresolvable_key`), not corruption;
 *  - that certificate's SHA-256 is the `seal_certificate_sha256` the row recorded;
 *  - the CMS actually verified against that same certificate, which is what
 *    `ValidationReport::$signerFingerprint` reports.
 *
 * The last one is the interesting one: it is what stops an artifact from being accepted
 * because *some* trusted key sealed it rather than the key the evidence names.
 *
 * ## The digest is recomputed, never trusted
 *
 * `ArtifactStore::digestOf()` streams the object back and hashes it. It never reads an
 * ETag: an ETag is a transfer checksum whose algorithm depends on how the object was
 * uploaded, and docs/HANDOFF.md section 12 forbids using one as this application's document
 * hash.
 *
 * ## What is skipped, and what is not
 *
 * Which artifacts are read is decided by {@see PublishedArtifactRule}, the same rule the
 * restore drill's inventory uses:
 *
 *  - **Artifacts whose purge was decided** (`envelopes.purge_decided_at`). The blob purge
 *    recorded, before deleting anything, that these bytes are going ({@see BlobPurger}), and it
 *    finishes what it decided even if `deleted_at` is later cleared by hand.
 *  - **Unpublished rows.** There are none in normal operation — the row is inserted with
 *    `published_at` set, in the publishing transaction — but a row without it describes an
 *    object no reader is entitled to yet.
 *
 * Both are counted, by reason, on {@see ArtifactVerificationRun::$exemptions}, so a report can
 * say how much it did not read and why.
 *
 * **A soft-deleted envelope is not skipped.** Soft deletion only schedules its bytes for the
 * purge: inside the grace period it can be undone, a hold on the envelope or its contract stops
 * the purge, and a contract correction can keep it again. Until the purge decides, the bytes
 * are promised and a missing one is a failure. A finding on such an envelope says so
 * (`envelope_state`), because the operator's next step differs: the object may have been lost,
 * or removed by a purge this database does not record (docs/operations/backups.md).
 *
 * ## Documents kept outside `artifacts`
 *
 * A module above this one can store documents through the same {@see ArtifactStore} without an
 * `artifacts` row — the Contracts module keeps imported executed PDFs and the letters of recorded
 * notices byte for byte, with its own SHA-256. {@see VerifiableDocuments} lists them, and each is
 * checked like an artifact that carries no seal: present, readable, and hashing to its recorded
 * digest. They are counted in the same totals and reported with the same problems, a finding
 * naming the document and what it belongs to (`document`, `contract`) in place of an
 * artifact and an envelope. Documents whose bytes retention removed are not listed. A run narrowed
 * to one seal key skips them: nothing here sealed them.
 *
 * The `--workspace` and `--since` filters narrow the run, and both are recorded on the run
 * row: a narrow run is not evidence about the artifacts it did not look at, and the probe
 * needs to be able to say so.
 */
final readonly class ArtifactIntegrityVerifier
{
    /**
     * Findings retained on the run row.
     *
     * Bounded because the pathological case — a whole disk unmounted — produces one finding
     * per artifact, and a JSON column holding a hundred thousand of them is a second
     * failure on top of the first. The counts are always exact; only the detail is capped.
     */
    public const MAX_FINDINGS = 50;

    /** Distinct stored-document objects whose reading is remembered at once; past it, one is read again. */
    private const DOCUMENT_MEMO_LIMIT = 10_000;

    public function __construct(
        private ConnectionInterface $db,
        private ArtifactStore $store,
        private ArtifactValidator $validator,
        private SealCertificateDirectory $certificates,
        private RetentionAnchors $anchors,
        private VerifiableDocuments $documents,
    ) {}

    /**
     * @param  string|null  $workspacePublicId  Restrict to one workspace, by public ULID.
     * @param  CarbonImmutable|null  $since  Only artifacts published at or after this moment.
     * @param  Closure(string, string, bool): void|null  $onArtifact  Called with the artifact
     *                                                                public id, its kind, and
     *                                                                whether it verified, so a
     *                                                                command can stream progress.
     * @param  string|null  $sealKeyId  Restrict to artifacts sealed under one key id — the
     *                                  post-rotation question, "do the documents sealed by the
     *                                  key I just retired still verify?" Documents kept outside
     *                                  `artifacts` carry no seal and are skipped.
     * @param  bool  $storedDocuments  Also check the documents {@see VerifiableDocuments} lists.
     *                                 Off only for a caller that already re-reads them another
     *                                 way (the restore drill's retained-object inventory). A run
     *                                 without them is returned but not recorded: the readiness
     *                                 probe reads the last recorded run as the verdict on every
     *                                 stored document, and this one did not read them all.
     */
    public function verify(
        ?string $workspacePublicId = null,
        ?CarbonImmutable $since = null,
        ?Closure $onArtifact = null,
        ?string $sealKeyId = null,
        bool $storedDocuments = true,
    ): ArtifactVerificationRun {
        $run = new ArtifactVerificationRun([
            'workspace_public_id' => $workspacePublicId,
            'published_since' => $since,
            'seal_key_id' => $sealKeyId,
            'started_at' => CarbonImmutable::now(),
        ]);

        if ($storedDocuments) {
            $run->save();
        }

        $checked = 0;
        $mismatches = 0;
        $missing = 0;
        $invalid = 0;
        $unresolvable = 0;
        $softDeleted = 0;
        $exemptions = [];
        $findings = [];

        foreach ($this->artifacts($workspacePublicId, $since, $sealKeyId) as $artifact) {
            $exemption = PublishedArtifactRule::exemption($artifact->published_at, $artifact->envelope_purge_decided_at);

            if ($exemption !== null) {
                $exemptions[$exemption->value] = ($exemptions[$exemption->value] ?? 0) + 1;

                continue;
            }

            $checked++;

            if ($artifact->envelope_deleted_at !== null) {
                $softDeleted++;
            }

            $problem = $this->inspect($artifact, $findings);

            match ($problem) {
                'digest_mismatch' => $mismatches++,
                'missing', 'unreadable' => $missing++,
                'invalid_signature' => $invalid++,
                'unresolvable_key' => $unresolvable++,
                default => null,
            };

            if ($onArtifact !== null) {
                $onArtifact((string) $artifact->public_id, (string) $artifact->kind, $problem === null);
            }
        }

        if ($storedDocuments && $sealKeyId === null) {
            /** @var array<string, array{0: string, 1: string|null}> $readings */
            $readings = [];

            foreach ($this->documents->forVerification($workspacePublicId, $since) as $document) {
                $checked++;
                $problem = $this->inspectDocument($document, $readings, $findings);

                match ($problem) {
                    'digest_mismatch' => $mismatches++,
                    'missing', 'unreadable' => $missing++,
                    default => null,
                };

                if ($onArtifact !== null) {
                    $onArtifact($document->publicId, $document->kind, $problem === null);
                }
            }
        }

        $run->fill([
            'finished_at' => CarbonImmutable::now(),
            'artifacts_checked' => $checked,
            'digest_mismatches' => $mismatches,
            'missing_objects' => $missing,
            'invalid_signatures' => $invalid,
            'unresolvable_keys' => $unresolvable,
            'passed' => $mismatches + $missing + $invalid + $unresolvable === 0,
            'findings' => $findings === [] ? null : $findings,
        ]);

        if ($storedDocuments) {
            $run->save();
            $run->refresh();
        }
        $run->exemptions = $exemptions;
        $run->softDeletedChecked = $softDeleted;

        return $run;
    }

    /**
     * Every artifact in scope, exempt ones included, read through the query builder and
     * streamed in id order.
     *
     * The rows come from {@see PublishedArtifactRule::rows()} so they are the restore drill's
     * rows too, soft-deleted envelopes included; the caller applies the same rule's exemptions.
     *
     * @return iterable<stdClass>
     */
    private function artifacts(?string $workspacePublicId, ?CarbonImmutable $since, ?string $sealKeyId = null): iterable
    {
        $query = PublishedArtifactRule::rows($this->db);

        if ($workspacePublicId !== null) {
            $query->where('workspaces.public_id', $workspacePublicId);
        }

        if ($since !== null) {
            $query->where('artifacts.published_at', '>=', $since);
        }

        if ($sealKeyId !== null) {
            $query->where('artifacts.seal_key_id', $sealKeyId);
        }

        /** @var iterable<stdClass> */
        return $query->lazyById(500, 'artifacts.id', 'id');
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     * @return string|null The problem kind, or null when the artifact verified.
     */
    private function inspect(stdClass $artifact, array &$findings): ?string
    {
        $disk = (string) $artifact->disk;
        $path = (string) $artifact->path;
        $expected = (string) $artifact->sha256;

        try {
            if (! $this->store->exists($disk, $path)) {
                $this->addFinding($findings, $artifact, 'missing', 'The object is not present on its disk.');

                return 'missing';
            }

            $actual = $this->store->digestOf($disk, $path);
        } catch (ArtifactStorageException) {
            $this->addFinding($findings, $artifact, 'unreadable', 'The object could not be read back.');

            return 'unreadable';
        }

        if (! hash_equals($expected, $actual)) {
            $this->addFinding($findings, $artifact, 'digest_mismatch', sprintf(
                'Recomputed SHA-256 %s does not match the recorded %s.',
                $actual,
                $expected,
            ));

            return 'digest_mismatch';
        }

        $kind = ArtifactKind::tryFrom((string) $artifact->kind);

        if ($kind === null || ! $kind->isSealed()) {
            return null;
        }

        // Only the sealed PDFs carry a seal: the executed agreement, and each document of a set
        // sealed on its own (issue #163). Re-running the validator on it is the second
        // half of the check: bytes that hash correctly and no longer validate would mean the
        // recorded digest and the seal disagree, which the digest comparison alone cannot see.
        try {
            $report = $this->validator->validate($this->store->get($disk, $path));
        } catch (ArtifactStorageException) {
            $this->addFinding($findings, $artifact, 'unreadable', 'The executed PDF could not be read back in full.');

            return 'unreadable';
        }

        if (! $report->isValid()) {
            $this->addFinding($findings, $artifact, 'invalid_signature', sprintf(
                'The seal no longer validates: %s',
                implode('; ', array_slice($report->failures, 0, 3)) ?: 'no failure was reported, but the report is not valid.',
            ));

            return 'invalid_signature';
        }

        return $this->checkAttribution($artifact, $report->signerFingerprint, $findings);
    }

    /**
     * Present, readable, and hashing to the digest recorded when it was stored. Several documents
     * can name one content-addressed object, so each object is read once per run.
     *
     * @param  array<string, array{0: string, 1: string|null}>  $readings  Object key => [state, digest].
     * @param  list<array<string, mixed>>  $findings
     * @return string|null The problem kind, or null when the document verified.
     */
    private function inspectDocument(VerifiableDocument $document, array &$readings, array &$findings): ?string
    {
        $key = $document->disk."\0".$document->path;

        if (! isset($readings[$key]) && count($readings) >= self::DOCUMENT_MEMO_LIMIT) {
            $readings = [];
        }

        $readings[$key] ??= $this->read($document->disk, $document->path);
        [$state, $actual] = $readings[$key];

        [$problem, $detail] = match (true) {
            $state === 'missing' => ['missing', 'The object is not present on its disk.'],
            $state === 'unreadable' => ['unreadable', 'The object could not be read back.'],
            ! hash_equals($document->sha256, (string) $actual) => ['digest_mismatch', sprintf(
                'Recomputed SHA-256 %s does not match the recorded %s.',
                (string) $actual,
                $document->sha256,
            )],
            default => [null, null],
        };

        if ($problem !== null && count($findings) < self::MAX_FINDINGS) {
            // Identifiers and digests only, as for an artifact: never the storage key.
            $findings[] = [
                'document' => $document->publicId,
                $document->ownerType => $document->ownerPublicId,
                'workspace' => $document->workspacePublicId,
                'kind' => $document->kind,
                'problem' => $problem,
                'detail' => (string) $detail,
            ];
        }

        return $problem;
    }

    /**
     * @return array{0: string, 1: string|null} `read` with the recomputed digest, or `missing` / `unreadable`.
     */
    private function read(string $disk, string $path): array
    {
        try {
            if (! $this->store->exists($disk, $path)) {
                return ['missing', null];
            }

            return ['read', $this->store->digestOf($disk, $path)];
        } catch (ArtifactStorageException) {
            return ['unreadable', null];
        }
    }

    /**
     * Check the artifact against the certificate for the key id it recorded.
     *
     * This is the half that survives a rotation. Nothing here reads the active seal
     * configuration: the key id comes off the row, the certificate comes out of the
     * directory, and a deployment that has rotated three times answers all four generations
     * the same way.
     *
     * @param  list<array<string, mixed>>  $findings
     * @return string|null The problem kind, or null when attribution held.
     */
    private function checkAttribution(stdClass $artifact, string $signerFingerprint, array &$findings): ?string
    {
        $keyId = (string) ($artifact->seal_key_id ?? '');
        $recordedFingerprint = strtolower((string) ($artifact->seal_certificate_sha256 ?? ''));

        if ($keyId === '') {
            // Pre-rotation rows, and any artifact sealed before the key id was recorded.
            // Nothing to resolve, and inventing a failure here would report history as a
            // fault. The seal itself was already checked above.
            return null;
        }

        try {
            $certificate = $this->certificates->certificateFor($keyId);
        } catch (SealingException $exception) {
            $this->addFinding($findings, $artifact, 'unresolvable_key', sprintf(
                'The artifact was sealed under key id "%s", which this deployment cannot resolve to a '
                .'certificate: %s',
                $keyId,
                $exception->getMessage(),
            ));

            return 'unresolvable_key';
        }

        if ($recordedFingerprint !== '' && ! $certificate->matchesFingerprint($recordedFingerprint)) {
            $this->addFinding($findings, $artifact, 'unresolvable_key', sprintf(
                'The certificate configured for key id "%s" has SHA-256 %s, but the artifact records %s. '
                .'The wrong certificate is registered for this key id.',
                $keyId,
                $certificate->fingerprint,
                $recordedFingerprint,
            ));

            return 'unresolvable_key';
        }

        // The CMS verified against *a* certificate. This is where we insist it was this one:
        // otherwise an artifact sealed by any key the library could read would pass as an
        // artifact sealed by the key the evidence names.
        if ($signerFingerprint !== '' && ! hash_equals($certificate->fingerprint, strtolower($signerFingerprint))) {
            $this->addFinding($findings, $artifact, 'invalid_signature', sprintf(
                'The seal verified against a certificate with SHA-256 %s, but the artifact records key id '
                .'"%s", whose certificate is %s.',
                strtolower($signerFingerprint),
                $keyId,
                $certificate->fingerprint,
            ));

            return 'invalid_signature';
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     */
    private function addFinding(array &$findings, stdClass $artifact, string $problem, string $detail): void
    {
        if (count($findings) >= self::MAX_FINDINGS) {
            return;
        }

        // Identifiers and digests only. A storage key is never recorded here: this row is
        // read by an operational probe, and the key carries the workspace identifier and
        // the digest in a form somebody could paste into a request.
        $findings[] = [
            'artifact' => (string) $artifact->public_id,
            'envelope' => (string) $artifact->envelope_public_id,
            'workspace' => (string) $artifact->workspace_public_id,
            'kind' => (string) $artifact->kind,
            'problem' => $problem,
            'detail' => $detail,
            'envelope_soft_deleted' => $artifact->envelope_deleted_at !== null,
            'envelope_state' => $this->envelopeState($artifact),
        ];
    }

    /**
     * What an operator needs to know about the envelope behind a finding, or null for a live,
     * unheld one.
     *
     * A soft-deleted envelope with no purge decision is the case that needs explaining: its bytes
     * are still promised, so the finding is real, but the object may have been removed by a purge
     * that this database does not record (an older snapshot, or a purge from before decisions were
     * recorded). Nothing here infers which; it only says the question exists. The hold's reason
     * is not copied: the run row is read by an operational probe.
     */
    private function envelopeState(stdClass $artifact): ?string
    {
        $notes = [];

        if ($artifact->envelope_deleted_at !== null) {
            $notes[] = sprintf(
                'envelope soft-deleted at %s with no purge decided, so its artifacts must still exist',
                (string) $artifact->envelope_deleted_at,
            );
        }

        if ($artifact->envelope_legal_hold_at !== null) {
            $notes[] = 'envelope under legal hold';
        }

        $heldByAnchor = $this->anchors
            ->whereHeld($this->db->table('envelopes')->where('envelopes.id', (int) $artifact->envelope_id))
            ->exists();

        if ($heldByAnchor) {
            $notes[] = 'held by a contract it belongs to';
        }

        return $notes === [] ? null : implode('; ', $notes);
    }
}

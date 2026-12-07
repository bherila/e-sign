<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Finalization;

use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\Exceptions\FinalizationException;
use App\Domain\Evidence\Sealing\Exceptions\SealingException;
use App\Domain\Evidence\Sealing\Exceptions\SealKeyUnknownException;
use App\Domain\Evidence\Sealing\ManifestSealer;
use App\Domain\Evidence\Sealing\SealCertificate;
use App\Domain\Evidence\Sealing\SealCertificateDirectory;
use App\Domain\Preparation\Documents\DocumentBlobStore;
use App\Domain\Preparation\Documents\Models\DocumentRevision;
use App\Domain\Preparation\Documents\RevisionKind;
use App\Domain\Signing\Fields\CanonicalValue;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Throwable;
use ZipArchive;

/**
 * Builds the evidence export docs/HANDOFF.md section 8 requires: "the original, reviewed
 * revision, executed PDF, machine-readable evidence, human-readable completion report,
 * certificate chain, validation report, and explicit digests".
 *
 * Every one of those is a separate file in the archive, and `manifest.json` lists each with
 * its SHA-256 and a sentence saying what that digest covers. The manifest is the reason the
 * export is useful at all: a zip of seven files with no statement of which digest belongs to
 * which object is a pile of bytes, not evidence.
 *
 * ## The manifest is sealed
 *
 * `manifest.json.p7s` is a detached CMS signature by the service seal over the exact bytes of
 * `manifest.json` ({@see ManifestSealer}). Without it anyone holding the archive could edit a
 * member and re-list its digest, and the manifest would agree. With it, that rewrite needs the
 * seal key.
 *
 * The key is the one active **at export time**, not the one that sealed the executed PDF: an
 * export is written now, and after a rotation the retired key's private half may be gone. The
 * manifest names both — `seal_key_id`/`seal_certificate_sha256` for the PDF seal, and
 * `manifest_seal.seal_key_id`/`manifest_seal.certificate_sha256` for the manifest signature —
 * and the signature covers those names too. The signature file cannot be listed in the manifest
 * it signs, so it is the one member `files` does not name.
 *
 * It is still the service vouching for itself. A party who does not trust the service's copy of
 * the evidence has no more reason to trust its signature over its own list of it; what the seal
 * adds is that the export cannot be altered after it left the service without the key.
 *
 * When no usable seal key is configured at export time (a development or test deployment, or a
 * production key that has expired), the export is still written — it is how parties get their
 * evidence back, and the evidence is intact — but it says so: `manifest_seal.sealed` is false,
 * `manifest_seal.reason` and `notes` say why, and there is no `.p7s`. That mirrors the PDF seal,
 * which refuses the same material for the same typed reasons and never skips silently. Once a
 * key *is* usable, a failure to sign is the export's failure: a manifest that already names its
 * signer is never shipped without the signature.
 *
 * ## Which certificate is bundled
 *
 * `seal-certificate.pem` is the certificate the executed PDF was sealed under — resolved by
 * the `seal_key_id` the artifact recorded, through {@see SealCertificateDirectory}, and
 * bundled only if it hashes to the `seal_certificate_sha256` the artifact recorded. It is
 * never read from the active seal configuration: after a rotation that would put the new
 * key's certificate beside a manifest naming the old one. When the recorded certificate is not
 * available on this deployment (its key id is not configured, its file cannot be read, or the
 * file configured for it is a different certificate), nothing is substituted. The archive
 * carries `seal-certificate-unavailable.txt` saying which certificate is missing and why, and
 * the manifest records `seal_certificate_included: false`. The certificate is also embedded in
 * the executed PDF's signature, which is what actually verifies it.
 *
 * The archive is written to a temporary file rather than built in memory, because an export
 * is the one operation whose size is the sum of every artifact plus the original upload, and
 * the caller streams it. Deleting that file is the caller's job, which is why the path is
 * returned rather than a response.
 *
 * For the same reason no member is ever held whole in memory. Each is copied from its storage
 * stream into a private staging file in fixed-size chunks and hashed as it is copied
 * ({@see ExportStaging}); only paths, digests and lengths are kept, and the archive reads the
 * staged files itself when it is closed. Peak memory is therefore a few chunks plus the
 * manifest, whatever the size of the document set; the temporary disk it needs instead is in
 * docs/operations/deploy-docker.md ("Evidence export: memory and temporary space").
 */
final readonly class EvidenceExporter
{
    public const MANIFEST = 'manifest.json';

    public const MANIFEST_VERSION = 2;

    /** The detached CMS signature over the exact bytes of {@see self::MANIFEST}. */
    public const MANIFEST_SIGNATURE = 'manifest.json.p7s';

    /** The file an export carries in place of the certificate when it cannot be bundled. */
    public const CERTIFICATE_UNAVAILABLE = 'seal-certificate-unavailable.txt';

    public function __construct(
        private ArtifactStore $store,
        private DocumentBlobStore $documents,
        private SealCertificateDirectory $certificates,
        private ManifestSealer $manifestSealer,
    ) {}

    /**
     * Write the export and return the temporary file's absolute path.
     *
     * @throws FinalizationException When the envelope has no published evidence, or a member
     *                               cannot be read.
     */
    public function bundle(Envelope $envelope): string
    {
        $artifacts = Artifact::query()
            ->where('envelope_id', $envelope->getKey())
            ->whereNotNull('published_at')
            ->orderBy('slot')
            ->get()
            // Kind and slot: a document set has one `executed_document` per member (issue #163).
            ->keyBy(static fn (Artifact $artifact): string => $artifact->kind->value.':'.$artifact->slot);

        if ($artifacts->isEmpty()) {
            throw new FinalizationException(
                'That envelope has no published artifacts, so there is nothing to export. An export '
                .'of a partial execution would look like a record of one.',
            );
        }

        $staging = ExportStaging::create();

        try {
            $members = [];

            foreach (ArtifactKind::cases() as $kind) {
                foreach ($artifacts->filter(static fn (Artifact $artifact): bool => $artifact->kind === $kind) as $artifact) {
                    $members[$this->memberName($kind, $artifact->slot)] = $this->recorded(
                        $staging->fromStream($this->store->readStream($artifact->disk, $artifact->path)),
                        $artifact->sha256,
                        $this->coversFor($kind, $artifact->slot),
                    );
                }
            }

            foreach ($this->documentRevisions($envelope) as $name => $revision) {
                $members[$name] = $this->recorded(
                    $staging->fromStream($this->revisionStream($revision)),
                    $revision->sha256,
                    str_ends_with($name, 'original-upload.pdf')
                        ? 'The uploaded document exactly as received, never re-rendered or re-sealed.'
                        : 'The reviewed revision every acceptance is bound to.',
                );
            }

            $executed = $artifacts->get(ArtifactKind::ExecutedPdf->value.':0');
            $executed = $executed instanceof Artifact ? $executed : null;

            $certificate = $this->certificateChain($executed);

            if ($certificate['pem'] !== null) {
                $members['seal-certificate.pem'] = [
                    'staged' => $staging->fromString($certificate['pem']),
                    'covers' => 'The service seal certificate, leaf first, followed by any chain configured '
                        .'above it. This is the certificate the executed PDF was sealed under: it was resolved '
                        .'by the seal key id the artifact recorded and its SHA-256 fingerprint matches the one '
                        .'the artifact recorded. It is not a certificate belonging to any signer.',
                ];
            } else {
                $members[self::CERTIFICATE_UNAVAILABLE] = [
                    'staged' => $staging->fromString($certificate['notice']."\n"),
                    'covers' => 'Why this export carries no seal certificate file. Nothing was substituted for it.',
                ];
            }

            if ($executed !== null && $executed->validation_report !== null) {
                $members['validation-report.json'] = [
                    'staged' => $staging->fromString(CanonicalValue::encode($executed->validation_report)),
                    'covers' => 'What the sealed executed PDF turned out to be when its bytes were read back '
                        .'before publication. An in-process check, not an independent one.',
                ];
            }

            return $this->write($envelope, $members, $executed, $certificate['notice']);
        } finally {
            // After write() has closed the archive: the archive reads staged files on close.
            $staging->cleanUp();
        }
    }

    /**
     * A staged copy of a stored object, refused unless it hashes to the digest its record names.
     *
     * Checked as each member is staged, so a mismatch stops the export before anything else is
     * read, and before an archive exists.
     *
     * @return array{staged: StagedMember, covers: string}
     */
    private function recorded(StagedMember $staged, string $recordedSha256, string $covers): array
    {
        if (! hash_equals($recordedSha256, $staged->sha256)) {
            throw new FinalizationException(
                'A file read for the evidence export does not hash to the digest its record names, '
                .'so the export is refused rather than shipped with a mismatch in it.',
            );
        }

        return ['staged' => $staged, 'covers' => $covers];
    }

    /**
     * A read stream over a document revision's stored bytes.
     *
     * @return resource
     *
     * @throws FinalizationException When the object is missing or unreadable.
     */
    private function revisionStream(DocumentRevision $revision)
    {
        try {
            $stream = $this->documents->disk($revision->disk)->readStream($revision->path);
        } catch (Throwable) {
            $stream = null;
        }

        if (! is_resource($stream)) {
            throw new FinalizationException(
                'A document revision named by this envelope could not be read, so the export would '
                .'be missing a file it claims to contain.',
            );
        }

        return $stream;
    }

    /**
     * @param  array<string, array{staged: StagedMember, covers: string}>  $members
     * @param  string|null  $certificateNotice  Why the seal certificate is not bundled, or null when it is.
     */
    private function write(Envelope $envelope, array $members, ?Artifact $executed, ?string $certificateNotice): string
    {
        $path = tempnam(ExportStaging::workingDirectory(), 'esign-evidence-');

        if ($path === false) {
            throw new FinalizationException('A temporary file for the evidence export could not be created.');
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            @unlink($path);

            throw new FinalizationException('The evidence export archive could not be opened for writing.');
        }

        try {
            $entries = [];

            foreach ($members as $name => $member) {
                // The archive reads the staged file when it is closed, in its own buffers: no
                // member is ever held whole in PHP memory.
                if (! $zip->addFile($member['staged']->path, $name)) {
                    throw new FinalizationException('A file could not be added to the evidence export archive.');
                }

                $entries[] = [
                    'file' => $name,
                    'sha256' => $member['staged']->sha256,
                    'bytes' => $member['staged']->bytes,
                    'covers' => $member['covers'],
                ];
            }

            $signer = $this->manifestSigner();
            $signingCertificate = $signer['certificate'];

            $manifest = CanonicalValue::encode([
                'manifest_version' => self::MANIFEST_VERSION,
                'encoding' => 'esign.export-manifest.v2',
                'envelope' => $envelope->public_id,
                'title' => $envelope->title,
                'exported_at' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
                'assurance_level_reached' => $executed?->assurance_level_reached?->value,
                // The key that sealed the executed PDF, as the artifact recorded it.
                'seal_key_id' => $executed?->seal_key_id ?? '',
                'seal_certificate_sha256' => $executed?->seal_certificate_sha256 ?? '',
                'seal_certificate_included' => $certificateNotice === null,
                // The key that signs this manifest: the one active at export time.
                'manifest_seal' => $signingCertificate === null
                    ? ['sealed' => false, 'reason' => $signer['reason']]
                    : [
                        'sealed' => true,
                        'signature_file' => self::MANIFEST_SIGNATURE,
                        'format' => 'CMS (PKCS #7) SignedData, detached, DER, over the exact bytes of '.self::MANIFEST,
                        'seal_key_id' => $signingCertificate->keyId,
                        'certificate_sha256' => $signingCertificate->fingerprint,
                        'certificate_subject' => $signingCertificate->subject,
                    ],
                'files' => $entries,
                'notes' => [
                    ...($certificateNotice === null ? [] : [$certificateNotice]),
                    'Every digest above is SHA-256 over the complete bytes of the named file, computed '
                        .'outside that file.',
                    $signingCertificate === null
                        ? 'This manifest is NOT sealed: '.$signer['reason'].' Nothing in this export detects a '
                            .'consistent rewrite of this manifest and the files it lists. The seal inside '
                            .$this->memberName(ArtifactKind::ExecutedPdf).' is unaffected.'
                        : self::MANIFEST_SIGNATURE.' is a detached CMS signature over the exact bytes of this '
                            .'manifest, made at export time by the service seal key named in manifest_seal. That key '
                            .'can differ from the one that sealed '.$this->memberName(ArtifactKind::ExecutedPdf)
                            .' (seal_key_id above) when the seal has been rotated since. The signing certificate and '
                            .'any chain are inside the signature. It shows that this manifest, and through its '
                            .'digests every file it lists, has not changed since export by anyone without the seal '
                            .'key. It is the service vouching for its own inventory, not an independent witness.',
                    'The completion report is a report, not an X.509 certificate.',
                    'scripts/verify-evidence.php in the e-sign source tree recomputes, from this archive alone, '
                        .'every digest whose inputs it carries, checks the manifest signature, and names the digests '
                        .'that need records only the service holds. A clean result shows the files are consistent; '
                        .'it is not an independent witness.',
                ],
            ]);

            $zip->addFromString(self::MANIFEST, $manifest);

            if ($signingCertificate !== null) {
                // Signed once the bytes are final, over exactly the bytes the archive holds. A
                // failure here fails the export: the manifest already names its signer.
                $zip->addFromString(
                    self::MANIFEST_SIGNATURE,
                    $this->manifestSealer->sign($manifest, $signingCertificate->fingerprint),
                );
            }
        } catch (Throwable $exception) {
            // Nothing pending is written: the archive is abandoned, not finished.
            $zip->unchangeAll();
            $zip->close();
            @unlink($path);

            throw $exception instanceof FinalizationException
                ? $exception
                : new FinalizationException(
                    'The evidence export could not be written: '.$exception->getMessage(),
                    previous: $exception,
                );
        }

        // Closing is where the staged members are actually read and compressed, so its failure
        // is the export's failure.
        if (! $zip->close()) {
            @unlink($path);

            throw new FinalizationException('The evidence export archive could not be written.');
        }

        return $path;
    }

    /**
     * The seal certificate the manifest will be signed under, or why it will not be signed.
     *
     * Every {@see SealingException} the seal material can raise (none configured, unreadable,
     * expired, a key that does not match its certificate) is the refusal the PDF seal would
     * make for the same material. Here it becomes a plain statement in the export rather than
     * a missing file. The messages never name a filesystem path.
     *
     * @return array{certificate: SealCertificate, reason: null}|array{certificate: null, reason: string}
     */
    private function manifestSigner(): array
    {
        try {
            return ['certificate' => $this->manifestSealer->identity(), 'reason' => null];
        } catch (SealingException $exception) {
            return [
                'certificate' => null,
                'reason' => 'no usable service seal key was configured on this deployment when it was exported ('
                    .rtrim($exception->getMessage(), '.').').',
            ];
        }
    }

    /**
     * The original upload and the reviewed revision, when the document row still holds them.
     *
     * @return array<string, DocumentRevision>
     */
    private function documentRevisions(Envelope $envelope): array
    {
        $set = $envelope->documentSet();

        // A document set (issue #163): every member's original and reviewed revision, numbered
        // by position so a reader can match each to `document_set` in the evidence.
        if ($set->isMultiple()) {
            $found = [];

            foreach ($set->entries as $entry) {
                foreach ($this->revisionPair($entry->revisionId) as $label => $revision) {
                    $found['document-'.$entry->position.'-'.$label] = $revision;
                }
            }

            return $found;
        }

        return $this->revisionPair((int) $envelope->document_revision_id);
    }

    /**
     * The reviewed revision and, when it is a different file, the upload it came from.
     *
     * @return array<string, DocumentRevision>
     */
    private function revisionPair(int $reviewId): array
    {
        $review = DocumentRevision::query()->find($reviewId);

        if ($review === null) {
            return [];
        }

        $found = ['reviewed-revision.pdf' => $review];

        $original = DocumentRevision::query()
            ->where('document_id', $review->document_id)
            ->where('kind', RevisionKind::Original->value)
            ->orderBy('id')
            ->first();

        if ($original !== null && $original->getKey() !== $review->getKey()) {
            $found = ['original-upload.pdf' => $original, ...$found];
        }

        return $found;
    }

    /**
     * The certificate (and chain) the executed PDF was sealed under, or why it cannot be given.
     *
     * Resolved by the key id the artifact recorded and accepted only when it hashes to the
     * fingerprint the artifact recorded — so a rotation, or a retired key id pointed at the
     * wrong file, can never put a different certificate beside a manifest that names this one.
     *
     * The notice names the key id and fingerprint, never a filesystem path: an export leaves
     * the deployment, and where the operator keeps certificates is not part of the evidence.
     *
     * @return array{pem: string|null, notice: string|null}
     */
    private function certificateChain(?Artifact $executed): array
    {
        $keyId = (string) ($executed?->seal_key_id ?? '');
        $fingerprint = strtolower((string) ($executed?->seal_certificate_sha256 ?? ''));

        if ($keyId === '' || $fingerprint === '') {
            return $this->certificateUnavailable(
                $keyId,
                $fingerprint,
                'the executed agreement did not record which seal key and certificate sealed it, so no '
                .'certificate can be confirmed to be the one that did',
            );
        }

        try {
            $certificate = $this->certificates->certificateFor($keyId);
        } catch (SealKeyUnknownException) {
            return $this->certificateUnavailable(
                $keyId,
                $fingerprint,
                'its seal key id is not configured on this deployment (neither the active key nor a '
                .'retired one)',
            );
        } catch (SealingException) {
            return $this->certificateUnavailable(
                $keyId,
                $fingerprint,
                'the certificate configured for its seal key id could not be read on this deployment',
            );
        }

        if (! $certificate->matchesFingerprint($fingerprint)) {
            return $this->certificateUnavailable(
                $keyId,
                $fingerprint,
                'the certificate configured for its seal key id does not match the fingerprint the '
                .'artifact recorded (SHA-256 '.$certificate->fingerprint.'), so it is not the certificate '
                .'that sealed it',
            );
        }

        return [
            'pem' => rtrim($certificate->certificatePem)."\n".ltrim($certificate->chainPem),
            'notice' => null,
        ];
    }

    /**
     * @return array{pem: null, notice: string}
     */
    private function certificateUnavailable(string $keyId, string $fingerprint, string $reason): array
    {
        return [
            'pem' => null,
            'notice' => 'No seal certificate is included in this export: the certificate the executed '
                .'agreement was sealed under (seal key id "'.($keyId === '' ? 'unrecorded' : $keyId).'", '
                .'certificate SHA-256 '.($fingerprint === '' ? 'unrecorded' : $fingerprint).') is not '
                .'available, because '.$reason.'. No other certificate was substituted. The certificate '
                .'is also embedded in the signature inside '.$this->memberName(ArtifactKind::ExecutedPdf)
                .', which is what verifies the seal.',
        ];
    }

    private function memberName(ArtifactKind $kind, int $slot = 0): string
    {
        return match ($kind) {
            ArtifactKind::ExecutedPdf => 'executed-agreement.pdf',
            ArtifactKind::CompletionReport => 'completion-report.pdf',
            ArtifactKind::EvidenceJson => 'evidence.json',
            ArtifactKind::ExecutedDocument => 'executed-document-'.$slot.'.pdf',
        };
    }

    private function coversFor(ArtifactKind $kind, int $slot = 0): string
    {
        return match ($kind) {
            ArtifactKind::ExecutedDocument => 'Document '.$slot.' of the set on its own: its pages with its field '
                .'values drawn and the completion report appended, sealed under the service certificate.',
            ArtifactKind::ExecutedPdf => 'The executed agreement: the reviewed revision with every field '
                .'value drawn on it and the completion report appended, sealed under the service '
                .'certificate.',
            ArtifactKind::CompletionReport => 'The human-readable report. The same content is the last '
                .'page of the executed agreement.',
            ArtifactKind::EvidenceJson => 'The machine-readable evidence document: every digest, what it '
                .'covers, the attestation chain, and the distinct acceptance and sealing times.',
        };
    }
}

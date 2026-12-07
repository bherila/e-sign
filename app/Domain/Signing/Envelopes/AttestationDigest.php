<?php

declare(strict_types=1);

namespace App\Domain\Signing\Envelopes;

use App\Domain\Signing\Fields\CanonicalValue;
use App\Domain\Signing\Fields\ClientEvidence;
use App\Domain\Signing\Models\RecipientAttestation;

/**
 * The digest that identifies one acceptance and links it to the one before it.
 *
 * Every fact that makes the acceptance what it is goes in, in a fixed order, under a
 * versioned encoding name — the same rule docs/HANDOFF.md section 8 sets for the wider
 * evidence encoding. `prev` is the previous acceptance's digest on the same envelope, or
 * null for the first, so removing or re-ordering an acceptance breaks every digest after it.
 *
 * What this proves and what it does not: the chain shows that the sequence of acceptances
 * has not been edited *by something that did not also recompute the chain*. It lives in a
 * database the application can write to, so it is not an independent witness, and
 * docs/HANDOFF.md section 8 requires saying so rather than implying tamper-proof storage.
 * Off-host checkpoints and signer copies are what make it one; they are a separate
 * deliverable.
 *
 * ## Two encodings, and which one a row used
 *
 * - **`esign.attestation.v1`** hashes the raw `session_ref` and the minimized client
 *   evidence itself. Neither is exported (the session reference is a credential-adjacent
 *   identifier, the client evidence is a network address and a user agent), so a v1 digest
 *   can only be recomputed by someone holding the database row. Rows written before v2 keep
 *   it for good: a stored digest is never re-encoded, because re-encoding it would be the
 *   application rewriting its own evidence.
 * - **`esign.attestation.v2`**, for every acceptance written since, hashes
 *   `session_ref_sha256` (SHA-256 of the reference) and `client_evidence_sha256` (SHA-256 of
 *   the canonical JSON of the minimized client evidence) in their places. Both digests are
 *   exported in `evidence.json`, so every v2 input is in the export and a reader can
 *   recompute the digest offline (`scripts/verify-evidence.php`) without being shown either
 *   secret. Binding a digest of a value binds the value, so nothing is lost.
 *
 * Which one a row used is `recipient_attestations.encoding`; null means v1, because the
 * column was added after every v1 row was written. {@see recompute()} dispatches on it, and
 * anything that re-verifies a chain must go through it rather than calling one encoding
 * directly.
 *
 * `accepted_at` is formatted to whole seconds in UTC, matching what the column stores, so
 * the digest of a row can be recomputed from the row. The client evidence is put back
 * through {@see ClientEvidence::minimize()} first, which is idempotent and emits the
 * allowlist's own key order: a MySQL `JSON` column does not preserve object key order, so
 * hashing the array as it comes back out of storage would give a different digest on MySQL
 * than on SQLite. The templates module records the same trap for its field schema.
 */
final class AttestationDigest
{
    /** The original encoding. Kept for verifying the rows written under it; never written again. */
    public const ENCODING = self::ENCODING_V1;

    public const ENCODING_V1 = 'esign.attestation.v1';

    /** What every new acceptance is written under. */
    public const ENCODING_V2 = 'esign.attestation.v2';

    /** The exact spelling of the acceptance instant that goes into the digest. */
    public const TIME_FORMAT = 'Y-m-d\TH:i:s\Z';

    /**
     * The v1 inputs `evidence.json` does not carry, so the v1 digest cannot be recomputed from
     * an export. Stated in the export beside every v1 row.
     *
     * @var list<string>
     */
    public const V1_PRIVILEGED_INPUTS = ['session_ref', 'client_evidence'];

    /**
     * The v2 inputs in the order they are hashed. Published in `evidence.json` so a reader can
     * rebuild the encoding without this source file.
     *
     * @var list<string>
     */
    public const V2_INPUTS = [
        'encoding',
        'envelope',
        'recipient',
        'document_sha256',
        'field_schema_sha256',
        'material_values_sha256',
        'consent_policy_version',
        'session_ref_sha256',
        'accepted_at',
        'verification_method',
        'client_evidence_sha256',
        'prev',
    ];

    /**
     * The `esign.attestation.v1` digest. Only for re-verifying rows written under it.
     *
     * @param  array<string, mixed>  $clientEvidence
     */
    public static function compute(
        string $envelopePublicId,
        string $recipientPublicId,
        string $documentSha256,
        string $fieldSchemaSha256,
        string $materialValuesSha256,
        string $consentPolicyVersion,
        string $sessionRef,
        string $acceptedAt,
        VerificationMethod $verificationMethod,
        array $clientEvidence,
        ?string $previousDigest,
    ): string {
        return hash('sha256', CanonicalValue::encode([
            'encoding' => self::ENCODING_V1,
            'envelope' => $envelopePublicId,
            'recipient' => $recipientPublicId,
            'document_sha256' => $documentSha256,
            'field_schema_sha256' => $fieldSchemaSha256,
            'material_values_sha256' => $materialValuesSha256,
            'consent_policy_version' => $consentPolicyVersion,
            'session_ref' => $sessionRef,
            'accepted_at' => $acceptedAt,
            'verification_method' => $verificationMethod->value,
            'client_evidence' => ClientEvidence::minimize($clientEvidence),
            'prev' => $previousDigest,
        ]));
    }

    /**
     * The `esign.attestation.v2` digest: every input is either exported or a digest that is.
     *
     * Keys in {@see V2_INPUTS} order. `scripts/verify-evidence.php` builds the same array from
     * `evidence.json`, and a test holds the two to the same bytes.
     */
    public static function computeV2(
        string $envelopePublicId,
        string $recipientPublicId,
        string $documentSha256,
        string $fieldSchemaSha256,
        string $materialValuesSha256,
        string $consentPolicyVersion,
        string $sessionRefSha256,
        string $acceptedAt,
        VerificationMethod $verificationMethod,
        string $clientEvidenceSha256,
        ?string $previousDigest,
    ): string {
        return hash('sha256', CanonicalValue::encode([
            'encoding' => self::ENCODING_V2,
            'envelope' => $envelopePublicId,
            'recipient' => $recipientPublicId,
            'document_sha256' => $documentSha256,
            'field_schema_sha256' => $fieldSchemaSha256,
            'material_values_sha256' => $materialValuesSha256,
            'consent_policy_version' => $consentPolicyVersion,
            'session_ref_sha256' => $sessionRefSha256,
            'accepted_at' => $acceptedAt,
            'verification_method' => $verificationMethod->value,
            'client_evidence_sha256' => $clientEvidenceSha256,
            'prev' => $previousDigest,
        ]));
    }

    /** SHA-256 of a session reference: what v2 binds and what the export carries. */
    public static function sessionRefSha256(string $sessionRef): string
    {
        return hash('sha256', $sessionRef);
    }

    /**
     * SHA-256 of the canonical JSON of the minimized client evidence.
     *
     * Minimized first, so the digest is the same however the array comes back out of storage
     * (see the class docblock). An empty evidence set encodes as `[]`, exactly as PHP's
     * `json_encode` writes an empty array.
     *
     * @param  array<string, mixed>  $clientEvidence
     */
    public static function clientEvidenceSha256(array $clientEvidence): string
    {
        return hash('sha256', CanonicalValue::encode(ClientEvidence::minimize($clientEvidence)));
    }

    /** The encoding a stored row was written under: null is v1, which predates the column. */
    public static function encodingOf(RecipientAttestation $attestation): string
    {
        $encoding = $attestation->encoding;

        return $encoding === null || $encoding === '' ? self::ENCODING_V1 : $encoding;
    }

    /**
     * Recompute a stored row's digest under the encoding it was written with.
     *
     * The v2 client-evidence digest is recomputed from the stored evidence rather than read
     * from the row's own `client_evidence_sha256`, so a row whose two columns disagree does not
     * verify.
     *
     * @throws \UnexpectedValueException For an encoding this release does not know.
     */
    public static function recompute(RecipientAttestation $attestation, string $envelopePublicId, string $recipientPublicId): string
    {
        $acceptedAt = $attestation->accepted_at->utc()->format(self::TIME_FORMAT);
        $clientEvidence = $attestation->client_evidence;

        return match (self::encodingOf($attestation)) {
            self::ENCODING_V1 => self::compute(
                $envelopePublicId,
                $recipientPublicId,
                $attestation->document_sha256,
                $attestation->field_schema_sha256,
                $attestation->material_values_sha256,
                $attestation->consent_policy_version,
                $attestation->session_ref,
                $acceptedAt,
                $attestation->verification_method,
                $clientEvidence,
                $attestation->prev_attestation_sha256,
            ),
            self::ENCODING_V2 => self::computeV2(
                $envelopePublicId,
                $recipientPublicId,
                $attestation->document_sha256,
                $attestation->field_schema_sha256,
                $attestation->material_values_sha256,
                $attestation->consent_policy_version,
                self::sessionRefSha256($attestation->session_ref),
                $acceptedAt,
                $attestation->verification_method,
                self::clientEvidenceSha256($clientEvidence),
                $attestation->prev_attestation_sha256,
            ),
            default => throw new \UnexpectedValueException(
                'Unknown attestation encoding "'.self::encodingOf($attestation).'"; this release cannot verify it.',
            ),
        };
    }

    /**
     * Whether a stored row still hashes to the digest it records, under its own encoding, and
     * (for v2) still records the client-evidence digest it was hashed with.
     */
    public static function verifies(RecipientAttestation $attestation): bool
    {
        $envelope = $attestation->envelope()->firstOrFail();
        $recipient = $attestation->recipient()->firstOrFail();

        if (! hash_equals($attestation->attestation_sha256, self::recompute($attestation, $envelope->public_id, $recipient->public_id))) {
            return false;
        }

        if (self::encodingOf($attestation) === self::ENCODING_V2) {
            return hash_equals(
                (string) $attestation->client_evidence_sha256,
                self::clientEvidenceSha256($attestation->client_evidence),
            );
        }

        return true;
    }
}

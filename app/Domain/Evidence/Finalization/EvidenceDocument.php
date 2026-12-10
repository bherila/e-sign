<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Finalization;

use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Sealing\AssuranceLevel;
use App\Domain\Evidence\Sealing\EvidenceBinding;
use App\Domain\Evidence\Sealing\ValidationReport;
use App\Domain\Preparation\Documents\DocumentSet;
use App\Domain\Signing\Envelopes\AttestationDigest;
use App\Domain\Signing\Fields\CanonicalValue;

/**
 * The machine-readable evidence document published alongside an executed agreement.
 *
 * docs/HANDOFF.md section 8 asks for "a versioned canonical evidence encoding" and, in the
 * same paragraph, for the thing that is usually missing from one: **"Define exactly which
 * object each digest covers."** Every digest in this document therefore appears with a
 * `covers` sentence next to it, and `digest_index` repeats the whole set in one flat list so
 * a verifier does not have to know the document's shape to check it.
 *
 * ## Three timestamps, never merged
 *
 * - **acceptance** — when a person assented, on the server clock, one per attestation. This
 *   is the only one that says anything about a human.
 * - **sealing** — when the service applied its seal. For PAdES B-T there is additionally a
 *   timestamp *token* from an external authority, and the two are different claims: the
 *   token is evidence the bytes existed by that time, the sealing time is this host's clock.
 * - **publication** — when the artifact rows committed. Deliberately `null` here, with the
 *   reason stated in the document itself: this file is written and durably stored *before*
 *   publication, so a publication time inside it would be a prediction. It is recorded on the
 *   artifact row and in the `signing_request.completed` audit event.
 *
 * ## Recomputable offline, or not, and saying which (`esign.evidence.v2`)
 *
 * Version 2 adds what a reader needs to recompute the digests from an export alone, and
 * says explicitly which ones still cannot be:
 *
 * - `field_schema.canonical_json` and `material_values.canonical_json` are the exact bytes
 *   `field_schema_sha256` and `material_values_sha256` are the SHA-256 of. Both are agreement
 *   content the parties were shown, not secrets. The material values also let a reader
 *   recompute every material field's own `value_sha256`.
 * - Every `attestation_chain` entry states its `encoding`. An `esign.attestation.v2` entry
 *   carries `client_evidence_sha256`, which with `session_ref_sha256` and the other exported
 *   fields is every input of its digest. An `esign.attestation.v1` entry says
 *   `recomputable: false` and names the `privileged_inputs` (the raw session reference and
 *   the client evidence) that only the database row holds.
 * - Every `digest_index` entry says whether it is `recomputable` from the export, and when
 *   not, which privileged inputs it needs; `verification` collects the exceptions and states
 *   the encodings a verifier has to reproduce. `scripts/verify-evidence.php` is that verifier.
 *
 * Recomputing the chain shows the export is internally consistent. It does not make the
 * chain an independent witness: the application that wrote it could have written a different,
 * equally consistent one, and the `limitations` say so.
 *
 * ## Bound into the seal (`seal_binding`)
 *
 * The part of this document that exists before sealing is hashed ({@see EvidenceSealBinding})
 * and the digest is written into every sealed PDF inside its signed byte range, so the seal
 * commits to the evidence as well as the evidence naming the seal. `seal_binding` states the
 * digest, where it is, and which members are and are not bound. It is not in `digest_index`:
 * it is a digest over the body rather than a digest the body records, and the verifier's
 * `seal-binding` check recomputes it.
 *
 * ## What is not here
 *
 * Storage disks and object keys, which never leave the application (docs/BLOB_STORAGE.md),
 * the raw session references and client evidence (digests only), signer-specific field
 * values such as signature images (digests only; they are drawn on the executed PDF), and
 * the evidence document's own digest, which cannot be inside itself. The exporter's
 * manifest carries that one.
 */
final readonly class EvidenceDocument
{
    /** The document format version, as the file itself reports it. */
    public const VERSION = 2;

    public const ENCODING = 'esign.evidence.v2';

    /** Names the shape of the `verification` section, which a verifier keys on. */
    public const VERIFICATION_ENCODING = 'esign.evidence-verification.v1';

    /** What a signer-specific field value's digest needs that the export does not carry. */
    public const FIELD_VALUE_PRIVILEGED_INPUTS = ['value'];

    /**
     * @param  array<string, string>  $artifactDigests  Artifact kind value => SHA-256 of its bytes.
     * @param  array<string, int>  $artifactSizes  Artifact kind value => byte count.
     * @param  array<int, string|null>  $documentValidations  A set member's position => the level its
     *                                                        own sealed copy was read back at.
     * @param  EvidenceBinding|null  $sealBinding  The binding written into the sealed PDFs, described in
     *                                             `seal_binding`. Null for a document that is not bound.
     */
    public static function build(
        FinalizationInput $input,
        int $generation,
        string $sealKeyId,
        string $sealCertificateSha256,
        string $sealSubject,
        string $sealDigestAlgorithm,
        ?string $timestampAuthority,
        AssuranceLevel $requested,
        ?AssuranceLevel $reached,
        ValidationReport $validation,
        string $sealedAt,
        array $artifactDigests,
        array $artifactSizes,
        array $documentValidations = [],
        ?EvidenceBinding $sealBinding = null,
    ): string {
        $digestIndex = [
            [
                'name' => 'document_sha256',
                'algorithm' => 'sha256',
                'value' => $input->documentSha256,
                'covers' => $input->hasDocumentSet()
                    ? 'The document set, as every attestation binds it: SHA-256 of the canonical JSON '
                        .'{"encoding":"'.DocumentSet::ENCODING.'","documents":[{"position":n,"sha256":"<review digest>"},...]} '
                        .'over every member\'s reviewed revision in order. See "document_set". Not the executed PDF.'
                    : 'The complete bytes of the reviewed document revision, as retained and as every '
                        .'attestation binds it. Not the executed PDF.',
                'recomputable' => true,
            ],
            [
                'name' => 'field_schema_sha256',
                'algorithm' => 'sha256',
                'value' => $input->fieldSchemaSha256,
                'covers' => 'The canonical JSON of the field schema copied onto the envelope at creation, with its '
                    .'anchors resolved at send: recipients, signing order, and every field definition with its '
                    .'native rectangle.',
                ...self::recomputability($input->fieldSchemaCanonicalJson !== null, ['field_schema']),
            ],
            [
                'name' => 'material_values_sha256',
                'algorithm' => 'sha256',
                'value' => $input->materialValuesSha256,
                'covers' => 'The canonical encoding of the agreement\'s shared content values only — the '
                    .'fields a signer\'s assent is bound to. Signer-specific values are excluded by design.',
                ...self::recomputability($input->materialValuesCanonicalJson !== null, ['material_values']),
            ],
        ];

        foreach ($input->documents as $member) {
            $digestIndex[] = [
                'name' => 'document_sha256:'.$member['position'],
                'algorithm' => 'sha256',
                'value' => $member['sha256'],
                'covers' => 'The complete bytes of document '.$member['position'].' of the set, its reviewed '
                    .'revision as retained.',
                'recomputable' => true,
            ];
        }

        $materialFields = self::materialFieldIds($input->materialValuesCanonicalJson);
        $fieldValues = array_map(
            static fn (array $value): array => [
                ...$value,
                ...self::recomputability(isset($materialFields[$value['field']]), self::FIELD_VALUE_PRIVILEGED_INPUTS),
            ],
            $input->valueDigests,
        );

        foreach ($fieldValues as $value) {
            $digestIndex[] = [
                'name' => 'field_value_sha256:'.$value['field'],
                'algorithm' => 'sha256',
                'value' => $value['value_sha256'],
                'covers' => 'The canonical JSON encoding of the stored value of field "'.$value['field'].'".'
                    .($value['recomputable']
                        ? ' The value is in material_values.canonical_json.'
                        : ' A signer-specific value (such as a signature image) is drawn on the executed PDF '
                            .'but not exported as data, so this digest needs the stored value to recompute.'),
                ...self::recomputability($value['recomputable'], self::FIELD_VALUE_PRIVILEGED_INPUTS),
            ];
        }

        $chain = array_map(self::chainEntry(...), $input->attestations);

        foreach ($chain as $attestation) {
            $digestIndex[] = [
                'name' => 'attestation_sha256:'.$attestation['attestation'],
                'algorithm' => 'sha256',
                'value' => $attestation['attestation_sha256'],
                'covers' => $attestation['encoding'] === AttestationDigest::ENCODING_V1
                    ? 'One acceptance, under '.AttestationDigest::ENCODING_V1.': the envelope and recipient '
                        .'identifiers, the document, schema and material-value digests, the consent version '
                        .'displayed, the raw session reference, the server acceptance time, the verification '
                        .'method, the minimized client evidence, and the previous acceptance\'s digest on this '
                        .'envelope. The session reference and client evidence are not exported.'
                    : 'One acceptance, under '.$attestation['encoding'].': the envelope and recipient '
                        .'identifiers, the document, schema and material-value digests, the consent version '
                        .'displayed, the SHA-256 of the session reference, the server acceptance time, the '
                        .'verification method, the SHA-256 of the minimized client evidence, and the previous '
                        .'acceptance\'s digest on this envelope. Every input is in this entry.',
                ...self::recomputability($attestation['recomputable'], $attestation['privileged_inputs']),
            ];
        }

        foreach ($artifactDigests as $kind => $digest) {
            $digestIndex[] = [
                'name' => 'artifact_sha256:'.$kind,
                'algorithm' => 'sha256',
                'value' => $digest,
                'covers' => 'The complete published bytes of the '.str_replace('_', ' ', (string) $kind)
                    .' artifact, computed outside that artifact.',
                'recomputable' => true,
            ];
        }

        $document = [
            'evidence_version' => self::VERSION,
            'encoding' => self::ENCODING,

            'envelope' => [
                'id' => $input->envelopePublicId,
                'workspace' => $input->workspacePublicId,
                'title' => $input->envelopeTitle,
                'consent_policy_version' => $input->consentPolicyVersion,
                'finalization_generation' => $generation,
            ],

            // For a set, `document` keeps its meaning (one retained revision and that file's
            // own digest) and names the first member; the set digest lives only under
            // `document_set`, never beside a revision it is not the hash of.
            'document' => $input->hasDocumentSet() ? [
                'reviewed_revision' => $input->documents[0]['revision'],
                'sha256' => $input->documents[0]['sha256'],
                'covers' => 'The first document of the set: its reviewed revision as retained byte-for-byte. '
                    .'Every document, and the digest an acceptance binds, are under "document_set".',
            ] : [
                'reviewed_revision' => $input->documentRevisionPublicId,
                'sha256' => $input->documentSha256,
                'covers' => 'The reviewed revision as retained byte-for-byte. The executed PDF is a new '
                    .'artifact built from it and is listed under "artifacts".',
            ],

            ...($input->hasDocumentSet() ? ['document_set' => [
                'encoding' => DocumentSet::ENCODING,
                'sha256' => $input->documentSha256,
                'covers' => 'The ordered set of reviewed revisions. A field\'s page counts across the whole set.',
                'documents' => array_map(static fn (array $member): array => [
                    'position' => $member['position'],
                    'title' => $member['title'],
                    'reviewed_revision' => $member['revision'],
                    'sha256' => $member['sha256'],
                    'first_page' => $member['first_page'],
                    'page_count' => $member['page_count'],
                    'executed_document_sha256' => $artifactDigests[ArtifactKind::ExecutedDocument->value.':'.$member['position']] ?? null,
                    'executed_document_assurance_level_reached' => $documentValidations[$member['position']] ?? null,
                ], $input->documents),
            ]] : []),

            'field_schema' => [
                'sha256' => $input->fieldSchemaSha256,
                'covers' => 'The canonical JSON of the copied field schema.',
                // The exact bytes the digest is over: recipients as prepared, signing order, and
                // every field definition. Null only when the stored schema no longer reproduces
                // the digest, which is then said rather than papered over.
                'canonical_json' => $input->fieldSchemaCanonicalJson,
                ...($input->fieldSchemaCanonicalJson === null ? ['note' => 'The stored field schema does not '
                    .'reproduce this digest in its canonical form, so it is not exported; the digest can only be '
                    .'checked against the envelope record.'] : []),
            ],

            'material_values' => [
                'sha256' => $input->materialValuesSha256,
                'covers' => 'The canonical encoding of the shared agreement content each acceptance is bound to.',
                'canonical_json' => $input->materialValuesCanonicalJson,
            ],

            'field_values' => $fieldValues,

            'attestation_chain' => $chain,

            'artifacts' => array_values(array_map(
                static fn (string $kind): array => [
                    'kind' => $kind,
                    'sha256' => $artifactDigests[$kind] ?? '',
                    'bytes' => $artifactSizes[$kind] ?? 0,
                ],
                array_keys($artifactDigests),
            )),

            'seal' => [
                'key_id' => $sealKeyId,
                'certificate_sha256' => $sealCertificateSha256,
                'certificate_subject' => $sealSubject,
                'digest_algorithm' => $sealDigestAlgorithm,
                'assurance_level_requested' => $requested->value,
                'assurance_level_reached' => $reached?->value,
                'timestamp_authority' => $timestampAuthority,
                'note' => 'The seal is the service\'s own organizational certificate applied to the executed '
                    .'document. It is not a personal certificate held by any signer, and no eIDAS advanced or '
                    .'qualified electronic signature is claimed.',
            ],

            ...($sealBinding instanceof EvidenceBinding
                ? ['seal_binding' => EvidenceSealBinding::section($sealBinding)]
                : []),

            'validation_report' => self::validationReport($validation),

            'timestamps' => [
                'acceptance' => array_values(array_map(
                    static fn (array $attestation): array => [
                        'attestation' => $attestation['attestation'],
                        'recipient' => $attestation['recipient'],
                        'accepted_at' => $attestation['accepted_at'],
                        'source' => 'server clock at the moment assent was recorded',
                    ],
                    $input->attestations,
                )),
                'sealing' => [
                    'sealed_at' => $sealedAt,
                    'source' => 'server clock when the seal was applied',
                    'timestamp_token' => $validation->hasSignatureTimestamp
                        ? 'an RFC 3161 signature timestamp token is present in the CMS; it is an external '
                            .'authority\'s claim about when these bytes existed, which is a different claim '
                            .'from the acceptance times above'
                        : null,
                ],
                'publication' => null,
                'publication_note' => 'This document is written and durably stored before the artifact rows are '
                    .'committed, so a publication time inside it would be a prediction. The publication instant '
                    .'is recorded on the artifact row and in the signing_request.completed audit event.',
            ],

            'digest_index' => $digestIndex,

            'verification' => self::verification($digestIndex),

            'limitations' => [
                'The acceptance chain lives in a database this application can write to, so it is not an '
                    .'independent witness. Off-host checkpoints and signer copies are what make it one.',
                'Recomputing every digest from an export proves the export is internally consistent and '
                    .'unaltered since it was written, not that what it records is true: the service that wrote '
                    .'it could have written a different, equally consistent record.',
                'Digests marked "recomputable": false need records only the service holds (named in '
                    .'"privileged_inputs"); an offline reader can check them only against those records.',
                'A validator running in this process shares the signing library, so it cannot find a fault '
                    .'common to both directions. Independent validation is a separate, external step.',
                'A cryptographically valid timestamp token is not a trusted one; trusting an authority is a '
                    .'relying party\'s decision, not this document\'s claim.',
            ],
        ];

        return CanonicalValue::encode($document);
    }

    /**
     * The binding to seal into the executed PDF, computed before there is a seal.
     *
     * The evidence document is built as it will be published, with every value that only
     * sealing produces left empty: the sealed PDFs' digests and sizes, the seal's key, level,
     * algorithm and authority, the validation report and the sealing time. The
     * {@see EvidenceSealBinding} projection leaves every one of those out, so the digest is the
     * one the published document will reproduce — and the finalizer checks that it does before
     * anything is published, rather than relying on this argument.
     */
    public static function sealBinding(
        FinalizationInput $input,
        int $generation,
        string $completionReportSha256,
        int $completionReportBytes,
    ): EvidenceBinding {
        return EvidenceSealBinding::bindingOf(self::build(
            input: $input,
            generation: $generation,
            sealKeyId: '',
            sealCertificateSha256: '',
            sealSubject: '',
            sealDigestAlgorithm: '',
            timestampAuthority: null,
            requested: $input->assuranceLevel,
            reached: null,
            validation: ValidationReport::unreadable([]),
            sealedAt: '',
            artifactDigests: [ArtifactKind::CompletionReport->value => $completionReportSha256],
            artifactSizes: [ArtifactKind::CompletionReport->value => $completionReportBytes],
        ));
    }

    /**
     * One `attestation_chain` entry, normalized to state its encoding and whether it can be
     * recomputed from this document.
     *
     * A v1 entry is captured without `encoding` and labelled v1 here rather than in the
     * capture, so the capture — and the snapshot digest of an all-v1 envelope — is unchanged.
     *
     * @param  array<string, mixed>  $attestation
     * @return array<string, mixed>
     */
    private static function chainEntry(array $attestation): array
    {
        $encoding = (string) ($attestation['encoding'] ?? AttestationDigest::ENCODING_V1);
        $recomputable = $encoding === AttestationDigest::ENCODING_V2;

        return [
            ...$attestation,
            'encoding' => $encoding,
            'recomputable' => $recomputable,
            'privileged_inputs' => $recomputable ? [] : AttestationDigest::V1_PRIVILEGED_INPUTS,
        ];
    }

    /**
     * `recomputable`, and the inputs it is waiting on when it is not.
     *
     * @param  list<string>  $privilegedInputs
     * @return array{recomputable: bool, privileged_inputs?: list<string>}
     */
    private static function recomputability(bool $recomputable, array $privilegedInputs): array
    {
        return $recomputable
            ? ['recomputable' => true]
            : ['recomputable' => false, 'privileged_inputs' => $privilegedInputs];
    }

    /**
     * Field ids whose value is in the material values, as a set.
     *
     * @return array<string, true>
     */
    private static function materialFieldIds(?string $canonicalJson): array
    {
        if ($canonicalJson === null) {
            return [];
        }

        $decoded = json_decode($canonicalJson, true, 512, JSON_THROW_ON_ERROR);
        $entries = is_array($decoded) && is_array($decoded['values'] ?? null) ? $decoded['values'] : [];
        $ids = [];

        foreach ($entries as $entry) {
            if (is_array($entry) && isset($entry['field'])) {
                $ids[(string) $entry['field']] = true;
            }
        }

        return $ids;
    }

    /**
     * The verification payload: what a verifier has to reproduce, and what it cannot.
     *
     * @param  list<array<string, mixed>>  $digestIndex
     * @return array<string, mixed>
     */
    private static function verification(array $digestIndex): array
    {
        return [
            'encoding' => self::VERIFICATION_ENCODING,
            'verifier' => 'scripts/verify-evidence.php in the e-sign source tree: plain PHP, no application, '
                .'run against the export archive or its extracted directory.',
            'canonical_json' => 'Every encoded structure is PHP json_encode output with JSON_UNESCAPED_SLASHES and '
                .'JSON_UNESCAPED_UNICODE: no insignificant whitespace, object keys in the order given, integral '
                .'numbers without a fraction. A canonical_json string is hashed exactly as it stands.',
            'attestation_encodings' => [
                AttestationDigest::ENCODING_V2 => [
                    'recomputable' => true,
                    'digest' => 'SHA-256 of the canonical JSON object with these keys, in this order. "encoding" '
                        .'is the encoding name, "envelope" is envelope.id, "prev" is prev_attestation_sha256 '
                        .'(null for the first acceptance), and every other key is the attestation_chain field '
                        .'of the same name.',
                    'inputs' => AttestationDigest::V2_INPUTS,
                ],
                AttestationDigest::ENCODING_V1 => [
                    'recomputable' => false,
                    'privileged_inputs' => AttestationDigest::V1_PRIVILEGED_INPUTS,
                    'note' => 'Hashes the raw session reference and the minimized client evidence, which are '
                        .'not exported. Its link to the previous acceptance (prev_attestation_sha256) can still '
                        .'be checked.',
                ],
            ],
            'not_recomputable' => array_values(array_map(
                static fn (array $entry): array => [
                    'name' => $entry['name'],
                    'privileged_inputs' => $entry['privileged_inputs'] ?? [],
                ],
                array_filter($digestIndex, static fn (array $entry): bool => ($entry['recomputable'] ?? false) === false),
            )),
            'not_a_witness' => 'Recomputing the chain shows these records are consistent with each other and with '
                .'the files exported beside them. It is not an independent witness to what happened.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function validationReport(ValidationReport $report): array
    {
        return [
            'signed' => $report->signed,
            'sub_filter' => $report->subFilter,
            'digest_algorithm' => $report->digestAlgorithm,
            'covers_whole_file' => $report->coversWholeFile,
            'cryptographically_sound' => $report->cryptographicallySound,
            'has_signature_timestamp' => $report->hasSignatureTimestamp,
            'revisions' => $report->revisions,
            'signer_subject' => $report->signerSubject,
            'signer_fingerprint' => $report->signerFingerprint,
            'failures' => $report->failures,
            'reached_level' => $report->reachedLevel()?->value,
        ];
    }
}

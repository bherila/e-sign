<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Finalization;

use App\Domain\Evidence\Sealing\EvidenceBinding;
use App\Domain\Signing\Fields\CanonicalValue;
use JsonException;
use stdClass;

/**
 * Which part of `evidence.json` the PDF seal commits to, and how its digest is computed
 * (`esign.seal-binding.v1`).
 *
 * ## The ordering problem
 *
 * The evidence names the sealed PDF by its SHA-256, records the level the seal was read back
 * at, and the moment it was applied. None of that exists until the seal does, and the seal
 * cannot then be changed to commit to it: a digest of the evidence inside the PDF would have to
 * include the digest of the PDF it is inside. So the seal binds the part of the evidence that
 * exists before sealing, and the evidence says exactly which part that is.
 *
 * ## The payload
 *
 * SHA-256 of the canonical JSON (`CanonicalValue`) of
 *
 * ```
 * {"encoding":"esign.seal-binding.v1","evidence":{
 *   "evidence_version", "encoding", "envelope", "document",
 *   "document_set"            (null without a set; each member without its executed_document_* keys),
 *   "field_schema", "material_values", "field_values", "attestation_chain",
 *   "completion_report"       (the artifacts entry of kind completion_report: kind, sha256, bytes),
 *   "acceptance_timestamps"   (timestamps.acceptance),
 *   "limitations"}}
 * ```
 *
 * every value copied verbatim from the evidence document (objects stay objects, keys keep their
 * order) and `null` where the document has no such member. The projection works on the bytes
 * of the published JSON, decoded, not on the array the application built, so it is the same
 * computation `scripts/verify-evidence.php` does from an export.
 *
 * {@see self::NOT_BOUND} lists the rest, with the reason each is left out. All of it is
 * either produced by sealing (circular), produced after it, or a restatement of the body that
 * is checked against the body by other means.
 *
 * ## What it adds, and what it does not
 *
 * Alteration of any bound member after sealing — an acceptance time, a material value, a
 * recipient in the canonical schema — no longer leaves a consistent export: the digest under
 * the seal stops matching, and no one without the seal key can re-seal it. It is still the
 * service's own key, so this is the service vouching for itself, not an independent witness.
 */
final class EvidenceSealBinding
{
    public const ENCODING = 'esign.seal-binding.v1';

    /** The members of the payload's `evidence` object, in order. */
    public const BOUND = [
        'evidence_version',
        'encoding',
        'envelope',
        'document',
        'document_set (without each member\'s executed_document_sha256 and executed_document_assurance_level_reached)',
        'field_schema',
        'material_values',
        'field_values',
        'attestation_chain',
        'artifacts[kind=completion_report] (as completion_report)',
        'timestamps.acceptance (as acceptance_timestamps)',
        'limitations',
    ];

    /** Everything else in the evidence document, and why the seal cannot or need not bind it. */
    public const NOT_BOUND = [
        'artifacts[kind=executed_pdf], artifacts[kind=executed_document:<n>]' => 'The SHA-256 and size of the sealed '
            .'PDFs themselves, which do not exist until the seal is applied: binding them would be circular.',
        'document_set.documents[].executed_document_sha256, executed_document_assurance_level_reached' => 'The same, '
            .'for each document of a set sealed on its own.',
        'seal' => 'Describes the seal that was applied: the level it was read back at, the digest algorithm and the '
            .'timestamp authority used. The CMS names its own signing certificate, which the verifier compares with '
            .'seal.certificate_sha256.',
        'validation_report' => 'The sealed bytes read back after sealing.',
        'timestamps.sealing, timestamps.publication, timestamps.publication_note' => 'Recorded when the seal was '
            .'applied, or not until publication.',
        'digest_index, verification' => 'A flat restatement of the digests in the body, including the sealed PDFs\' '
            .'own digests, and how to recompute them. The digest_index check holds every entry to the body.',
        'seal_binding' => 'This description, which carries the bound digest and cannot also be inside it.',
    ];

    /** The digest of the bound part of an evidence document, as published. */
    public static function digestOf(string $evidenceJson): string
    {
        return hash(EvidenceBinding::ALGORITHM, self::payloadOf($evidenceJson));
    }

    public static function bindingOf(string $evidenceJson): EvidenceBinding
    {
        return new EvidenceBinding(self::ENCODING, EvidenceBinding::ALGORITHM, self::digestOf($evidenceJson));
    }

    /**
     * The canonical JSON the digest is over.
     *
     * @throws JsonException
     */
    public static function payloadOf(string $evidenceJson): string
    {
        // Decoded to objects, so an empty `{}` re-encodes as `{}` and nothing changes shape.
        $evidence = json_decode($evidenceJson, false, 512, JSON_THROW_ON_ERROR);

        if (! $evidence instanceof stdClass) {
            throw new JsonException('An evidence document is a JSON object.');
        }

        $set = $evidence->document_set ?? null;

        if ($set instanceof stdClass) {
            $set = clone $set;
            $set->documents = array_map(
                static fn (mixed $member): mixed => self::without($member, ['executed_document_sha256', 'executed_document_assurance_level_reached']),
                is_array($set->documents ?? null) ? $set->documents : [],
            );
        }

        $report = null;

        foreach (is_array($evidence->artifacts ?? null) ? $evidence->artifacts : [] as $artifact) {
            if ($artifact instanceof stdClass && ($artifact->kind ?? null) === 'completion_report') {
                $report = $artifact;

                break;
            }
        }

        $timestamps = $evidence->timestamps ?? null;

        return CanonicalValue::encode([
            'encoding' => self::ENCODING,
            'evidence' => [
                'evidence_version' => $evidence->evidence_version ?? null,
                'encoding' => $evidence->encoding ?? null,
                'envelope' => $evidence->envelope ?? null,
                'document' => $evidence->document ?? null,
                'document_set' => $set,
                'field_schema' => $evidence->field_schema ?? null,
                'material_values' => $evidence->material_values ?? null,
                'field_values' => $evidence->field_values ?? null,
                'attestation_chain' => $evidence->attestation_chain ?? null,
                'completion_report' => $report,
                'acceptance_timestamps' => $timestamps instanceof stdClass ? ($timestamps->acceptance ?? null) : null,
                'limitations' => $evidence->limitations ?? null,
            ],
        ]);
    }

    /**
     * The `seal_binding` section of the evidence document.
     *
     * @return array<string, mixed>
     */
    public static function section(EvidenceBinding $binding): array
    {
        return [
            'encoding' => $binding->encoding,
            'algorithm' => $binding->algorithm,
            'sha256' => $binding->digest,
            'location' => 'Written before sealing into the document-level XMP metadata of every sealed PDF '
                .'(the executed PDF, and each document of a set sealed on its own), inside the signature /ByteRange: '
                .'property '.EvidenceBinding::XMP_PREFIX.':EvidenceDigest, beside Encoding and DigestAlgorithm, in '
                .'namespace '.EvidenceBinding::XMP_NAMESPACE,
            'covers' => 'SHA-256 of the canonical JSON {"encoding":"'.self::ENCODING.'","evidence":{...}} whose members '
                .'are copied verbatim from this document, in the order listed under "bound", null where absent. It '
                .'binds the evidence that exists before the seal is applied; "not_bound" lists the rest and why.',
            'bound' => self::BOUND,
            'not_bound' => array_map(
                static fn (string $path, string $reason): array => ['path' => $path, 'reason' => $reason],
                array_keys(self::NOT_BOUND),
                array_values(self::NOT_BOUND),
            ),
            'note' => 'The seal is the service\'s own key. A matching binding means the bound evidence has not changed '
                .'since the PDF was sealed unless someone holding that key re-sealed it; it is not an independent '
                .'witness.',
        ];
    }

    /**
     * @param  list<string>  $keys
     */
    private static function without(mixed $value, array $keys): mixed
    {
        if (! $value instanceof stdClass) {
            return $value;
        }

        $copy = clone $value;

        foreach ($keys as $key) {
            unset($copy->{$key});
        }

        return $copy;
    }
}

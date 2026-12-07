<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Finalization;

use App\Domain\Evidence\Sealing\AssuranceLevel;
use App\Domain\Identity\Branding\BrandResolver;
use App\Domain\Identity\Branding\LogoStore;
use App\Domain\Preparation\Documents\DocumentSetEntry;
use App\Domain\Preparation\Documents\Models\DocumentRevision;
use App\Domain\Preparation\Schema\RecipientDesignation;
use App\Domain\Signing\Envelopes\AttestationDigest;
use App\Domain\Signing\Fields\CanonicalValue;
use App\Domain\Signing\Fields\MaterialValues;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeFieldValue;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Models\RecipientAttestation;
use Carbon\CarbonImmutable;

/**
 * Everything a finalization renders from, captured once under the envelope lock.
 *
 * Step 1 of the staged publication (docs/ARCHITECTURE.md) is "capture the immutable
 * finalization input". This is that capture. Nothing in it is re-read while the expensive
 * work happens outside the lock, so a sender editing something concurrently cannot change
 * the document half way through being sealed — and, more importantly, cannot change it
 * between the moment it is sealed and the moment it is published.
 *
 * ## What the snapshot digest covers, and what it does not
 *
 * {@see digest()} covers identifiers and digests only: the revision the document bytes come
 * from and their SHA-256, the field schema digest, one digest per stored field value, the
 * material-values digest, the assurance level, every attestation's own chained digest, and
 * the captured logo's digest when one is present.
 * Two runs with the same snapshot digest were rendering the same document from the same
 * evidence, which is the precondition for reusing one run's uploaded bytes in another — the
 * crash-after-upload recovery path.
 *
 * The *values themselves* are deliberately outside the digest and outside what is persisted
 * on the run row. A signature value is a captured image; copying it into an operational table
 * would put signer biometrics-adjacent material somewhere it does not need to be, and would
 * make the run row grow with the document. They are read again from `envelope_field_values`,
 * which is safe because they are frozen by then: if anything did move, the recomputed
 * snapshot digest differs and no bytes are reused.
 *
 * `session_ref` is recorded as a digest rather than in the clear. It identifies a recipient
 * session, and docs/HANDOFF.md section 8 asks for minimized evidence rather than a
 * transcript. An `esign.attestation.v1` digest binds the raw value (and the raw client
 * evidence, which is not captured here at all), so it cannot be recomputed from what is
 * captured; an `esign.attestation.v2` digest binds `session_ref_sha256` and
 * `client_evidence_sha256`, both captured, so it can
 * ({@see AttestationDigest}). A v2 row carries `encoding` and `client_evidence_sha256`; a v1
 * row carries neither key, so its entry — and the snapshot digest of an envelope whose
 * acceptances are all v1 — is exactly what it was before v2 existed.
 *
 * ## Captured for offline verification, outside the digest
 *
 * {@see $fieldSchemaCanonicalJson} and {@see $materialValuesCanonicalJson} are the exact bytes
 * `field_schema_sha256` and `material_values_sha256` are the SHA-256 of. They go into
 * `evidence.json` so a reader of an export can recompute both digests, and they stay outside
 * the snapshot digest for the same reason the values do: their digests are already in it.
 */
final readonly class FinalizationInput
{
    /** Bumping this changes every future snapshot digest, so it is a format change. */
    public const ENCODING = 'esign.finalization-input.v1';

    /**
     * @param  list<array{field: string, type: string, value_sha256: string, set_by: string}>  $valueDigests
     * @param  array<string, mixed>  $values  Field id => stored value. Not hashed; see the class docblock.
     * @param  list<array{
     *     recipient: string,
     *     schema_recipient_id: string,
     *     designation: string,
     *     name: string,
     *     email: string,
     *     order_index: int,
     *     signed_at: string|null,
     *     attestation: string,
     *     attestation_sha256: string,
     *     prev_attestation_sha256: string|null,
     *     accepted_at: string,
     *     verification_method: string,
     *     otp_challenge: string|null,
     *     document_sha256: string,
     *     field_schema_sha256: string,
     *     material_values_sha256: string,
     *     consent_policy_version: string,
     *     session_ref_sha256: string,
     *     encoding?: string,
     *     client_evidence_sha256?: string
     * }>  $attestations
     */
    public function __construct(
        public string $envelopePublicId,
        public string $workspacePublicId,
        public string $envelopeTitle,
        public int $documentRevisionId,
        public string $documentRevisionPublicId,
        public string $documentSha256,
        public string $fieldSchemaSha256,
        public string $materialValuesSha256,
        public string $consentPolicyVersion,
        public AssuranceLevel $assuranceLevel,
        public array $valueDigests,
        public array $values,
        public array $attestations,
        public string $capturedAt,
        /**
         * A document set's members (issue #163), in order; empty for a single document, whose
         * revision is {@see $documentRevisionId}.
         *
         * @var list<array{position: int, title: string, revision_id: int, revision: string, sha256: string, page_count: int, first_page: int}>
         */
        public array $documents = [],
        /**
         * Who the agreement was sent by, as the workspace presents itself to recipients
         * (App\Domain\Identity\Branding\BrandResolver). Presentation only: outside the hashed
         * body, so a rename between two attempts is still the same input, and never part of
         * what anybody accepted.
         */
        public ?string $brandName = null,
        public ?string $brandSupportText = null,
        /** Re-encoded private image, captured once. Only its digest is persisted. */
        public ?string $brandLogoBytes = null,
        /** Deferred to rendering so the existing finalization failure path records it. */
        public bool $brandLogoUnavailable = false,
        /**
         * The field schema's canonical JSON, the bytes `field_schema_sha256` is the digest of; null
         * when the stored schema does not reproduce that digest, which the evidence then states
         * rather than exporting a schema that does not match. Not hashed; see the class docblock.
         */
        public ?string $fieldSchemaCanonicalJson = null,
        /** The `esign.material-values.v1` canonical JSON `material_values_sha256` is the digest of. Not hashed. */
        public ?string $materialValuesCanonicalJson = null,
    ) {}

    /**
     * Read the capture from a locked envelope.
     *
     * Every read goes through the query builder rather than a loaded relation, so a caller
     * holding a stale model cannot capture content the database no longer holds. Called
     * inside the transaction that holds the envelope lock.
     */
    public static function capture(Envelope $envelope): self
    {
        $revision = $envelope->documentRevision()->firstOrFail();
        $workspace = $envelope->workspace()->firstOrFail();

        /** @var array<string, EnvelopeRecipient> $recipients */
        $recipients = EnvelopeRecipient::query()
            ->where('envelope_id', $envelope->getKey())
            ->get()
            ->keyBy(static fn (EnvelopeRecipient $recipient): string => (string) $recipient->getKey())
            ->all();

        $valueRows = EnvelopeFieldValue::query()
            ->where('envelope_id', $envelope->getKey())
            ->orderBy('schema_field_id')
            ->get();

        $schema = $envelope->fieldSchema();
        $valueDigests = [];
        $values = [];

        foreach ($valueRows as $row) {
            $values[$row->schema_field_id] = $row->value;
            $valueDigests[] = [
                'field' => $row->schema_field_id,
                'type' => $schema->field($row->schema_field_id)?->type->value ?? 'unknown',
                'value_sha256' => $row->value_sha256,
                'set_by' => $row->set_by->value,
            ];
        }

        $attestations = [];

        foreach (RecipientAttestation::query()->where('envelope_id', $envelope->getKey())->orderBy('id')->get() as $attestation) {
            $recipient = $recipients[(string) $attestation->recipient_id] ?? null;

            $attestations[] = [
                'recipient' => $recipient?->public_id ?? '',
                'schema_recipient_id' => $recipient?->schema_recipient_id ?? '',
                // Signer or approver: what this acceptance *was* (issue #169). A cc recipient
                // never attests, so never appears here.
                'designation' => ($recipient?->designation ?? RecipientDesignation::Signer)->value,
                'name' => $recipient?->name ?? '',
                'email' => $recipient?->email ?? '',
                'order_index' => (int) ($recipient?->order_index ?? 0),
                'signed_at' => $recipient?->signed_at?->utc()->toIso8601ZuluString() ?? null,
                'attestation' => $attestation->public_id,
                'attestation_sha256' => $attestation->attestation_sha256,
                'prev_attestation_sha256' => $attestation->prev_attestation_sha256,
                'accepted_at' => $attestation->accepted_at->utc()->toIso8601ZuluString(),
                'verification_method' => $attestation->verification_method->value,
                'otp_challenge' => $attestation->otp_challenge_ref,
                'document_sha256' => $attestation->document_sha256,
                'field_schema_sha256' => $attestation->field_schema_sha256,
                'material_values_sha256' => $attestation->material_values_sha256,
                'consent_policy_version' => $attestation->consent_policy_version,
                'session_ref_sha256' => AttestationDigest::sessionRefSha256($attestation->session_ref),
                // Only for a v2 row, so a v1 row's entry keeps its pre-v2 shape and an all-v1
                // envelope keeps its snapshot digest.
                ...(AttestationDigest::encodingOf($attestation) === AttestationDigest::ENCODING_V1 ? [] : [
                    'encoding' => AttestationDigest::encodingOf($attestation),
                    'client_evidence_sha256' => (string) $attestation->client_evidence_sha256,
                ]),
            ];
        }

        $schemaJson = $schema->canonicalJson();

        $brand = app(BrandResolver::class)->forWorkspace($workspace);
        $logoBytes = null;
        $logoUnavailable = false;

        if ($brand->logoStorageKey !== null) {
            $logoBytes = app(LogoStore::class)->read($brand->logoStorageKey);

            if ($logoBytes === null || $brand->logoSha256 === null || ! hash_equals($brand->logoSha256, hash('sha256', $logoBytes))) {
                $logoBytes = null;
                $logoUnavailable = true;
            }
        }

        return new self(
            envelopePublicId: $envelope->public_id,
            workspacePublicId: $workspace->public_id,
            envelopeTitle: $envelope->title,
            documentRevisionId: (int) $revision->getKey(),
            documentRevisionPublicId: $revision->public_id,
            documentSha256: $envelope->document_sha256,
            fieldSchemaSha256: $envelope->field_schema_sha256,
            materialValuesSha256: MaterialValues::digest($schema, $valueRows),
            consentPolicyVersion: $envelope->consent_policy_version,
            assuranceLevel: $envelope->assurance_level,
            valueDigests: $valueDigests,
            values: $values,
            attestations: $attestations,
            capturedAt: CarbonImmutable::now()->utc()->toIso8601ZuluString(),
            documents: self::documentsOf($envelope),
            brandName: $brand->name,
            brandSupportText: $brand->supportText,
            brandLogoBytes: $logoBytes,
            brandLogoUnavailable: $logoUnavailable,
            fieldSchemaCanonicalJson: hash_equals((string) $envelope->field_schema_sha256, hash('sha256', $schemaJson)) ? $schemaJson : null,
            materialValuesCanonicalJson: MaterialValues::canonicalJson($schema, $valueRows),
        );
    }

    /**
     * The canonical form that is hashed and stored on the run row.
     *
     * `captured_at` is outside the hashed body on purpose: two attempts at the same envelope
     * are the same *input* even though they were captured at different instants, and the
     * whole point of the digest is to recognise that.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $body = $this->hashedBody();

        return [
            ...$body,
            'captured_at' => $this->capturedAt,
            'snapshot_sha256' => hash('sha256', CanonicalValue::encode($body)),
        ];
    }

    /** SHA-256 over the canonical hashed body. Equal digests mean equal rendering inputs. */
    public function digest(): string
    {
        return hash('sha256', CanonicalValue::encode($this->hashedBody()));
    }

    /**
     * @return list<string> Public ids of every attestation this finalization covers.
     */
    public function attestationIds(): array
    {
        return array_values(array_map(
            static fn (array $attestation): string => (string) $attestation['attestation'],
            $this->attestations,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function hashedBody(): array
    {
        return [
            'encoding' => self::ENCODING,
            'envelope' => $this->envelopePublicId,
            'workspace' => $this->workspacePublicId,
            'document_revision' => $this->documentRevisionPublicId,
            'document_sha256' => $this->documentSha256,
            'field_schema_sha256' => $this->fieldSchemaSha256,
            'material_values_sha256' => $this->materialValuesSha256,
            'consent_policy_version' => $this->consentPolicyVersion,
            'assurance_level' => $this->assuranceLevel->value,
            'field_values' => $this->valueDigests,
            'attestations' => $this->attestations,
            // A changed logo must not reuse an earlier attempt's rendered bytes. Omit the
            // key without a logo to preserve legacy unbranded snapshot digests.
            ...($this->brandLogoBytes === null ? [] : ['brand_logo_sha256' => hash('sha256', $this->brandLogoBytes)]),
            ...($this->brandLogoUnavailable ? ['brand_logo_unavailable' => true] : []),
            // Only for a set, so a single-document envelope's snapshot — and the digest an earlier
            // run recorded for it — is exactly what it always was.
            ...($this->documents === [] ? [] : ['documents' => array_map(
                static fn (array $document): array => array_diff_key($document, ['revision_id' => true]),
                $this->documents,
            )]),
        ];
    }

    /** True when the envelope carries a document set of two or more. */
    public function hasDocumentSet(): bool
    {
        return $this->documents !== [];
    }

    /**
     * @return list<array{position: int, title: string, revision_id: int, revision: string, sha256: string, page_count: int, first_page: int}>
     */
    private static function documentsOf(Envelope $envelope): array
    {
        $set = $envelope->documentSet();

        if (! $set->isMultiple()) {
            return [];
        }

        $publicIds = DocumentRevision::query()
            ->whereIn('id', array_map(static fn (DocumentSetEntry $entry): int => $entry->revisionId, $set->entries))
            ->pluck('public_id', 'id');

        return array_map(static fn (DocumentSetEntry $entry): array => [
            'position' => $entry->position,
            'title' => $entry->title,
            'revision_id' => $entry->revisionId,
            'revision' => (string) ($publicIds[$entry->revisionId] ?? ''),
            'sha256' => $entry->sha256,
            'page_count' => $entry->pageCount,
            'first_page' => $entry->firstPage,
        ], $set->entries);
    }
}

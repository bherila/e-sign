<?php

declare(strict_types=1);

namespace App\Domain\Signing\Envelopes;

use App\Domain\Identity\Models\Workspace;
use App\Domain\Preparation\Documents\DocumentSet;
use App\Domain\Preparation\Documents\Models\DocumentRevision;
use App\Domain\Preparation\Schema\Recipient as SchemaRecipient;
use App\Domain\Preparation\Schema\RecipientDesignation;
use App\Domain\Signing\Capture\ConsentPolicy;
use App\Domain\Signing\Contracts\EnvelopeEventSink;
use App\Domain\Signing\Exceptions\InvalidEnvelopeSnapshot;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeDocument;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Builds an envelope by copying a snapshot, and never by referencing its source.
 *
 * This is the one place a template, a document, or a consent policy is read on an envelope's
 * behalf. Afterwards the envelope holds its own copy of every one of them, so a template
 * edited tomorrow cannot change an agreement someone signs today (docs/HANDOFF.md section 6,
 * docs/ARCHITECTURE.md invariants 2 and 4). `source_template_version_id` is written for
 * provenance and is never dereferenced by this module.
 *
 * Two things are checked before anything is written, and both are refusals rather than
 * repairs:
 *
 * - **The declared digest must be the revision's digest.** A snapshot that says it is
 *   copying revision 12 but names different bytes is describing an agreement that does not
 *   exist, and every attestation would then bind a digest the stored document does not have.
 * - **Parallel mode requires a single signing stage.** A schema with `[["a"], ["b"]]` and a
 *   parallel mode is two contradictory instructions. Honouring one and dropping the other is
 *   the silent-no-op failure AGENTS.md rules out, so the factory refuses both.
 *
 * Recipients come from the copied schema's `recipients`, and their `order_index` from the
 * stage they occupy in `signing_order`. The field-schema validator already guarantees every
 * recipient appears in exactly one stage, so there is no recipient here without a place in
 * the order.
 */
final readonly class EnvelopeFactory
{
    public function __construct(private EnvelopeEventSink $sink) {}

    /**
     * @throws InvalidEnvelopeSnapshot
     */
    public function fromSnapshot(
        Workspace $workspace,
        EnvelopeSourceSnapshot $snapshot,
        ?User $createdBy = null,
    ): Envelope {
        // Every new agreement records the notice this release shows. One that recorded another
        // could not be signed: the page refuses an assent under a version it is not displaying.
        if ($snapshot->consentPolicyVersion !== ConsentPolicy::VERSION) {
            throw InvalidEnvelopeSnapshot::outdatedConsentPolicy($snapshot->consentPolicyVersion, ConsentPolicy::VERSION);
        }

        $revision = DocumentRevision::query()->with('document')->find($snapshot->documentRevisionId);

        if ($revision === null) {
            throw InvalidEnvelopeSnapshot::unknownDocumentRevision($snapshot->documentRevisionId);
        }

        if ($revision->document?->workspace_id !== $workspace->getKey()) {
            throw InvalidEnvelopeSnapshot::documentNotInWorkspace($snapshot->documentRevisionId);
        }

        $set = $this->documentSet($workspace, $revision, $snapshot);

        // What every acceptance will bind: the revision's own digest for one document, the set
        // digest for a set (docs/preparation/document-sets.md). Checked, never trusted.
        if ($set->digest() !== $snapshot->documentSha256) {
            throw InvalidEnvelopeSnapshot::digestMismatch($snapshot->documentSha256, $set->digest());
        }

        $pages = $set->totalPages();

        foreach ($snapshot->fieldSchema->fields as $field) {
            if ($set->isMultiple() && $field->page > $pages) {
                throw InvalidEnvelopeSnapshot::invalidProperty(
                    'field_schema',
                    'field "'.$field->id.'" is on page '.$field->page.' and the document set has '.$pages.' pages.',
                );
            }
        }

        $stages = count($snapshot->fieldSchema->signingOrder);

        if ($snapshot->signingMode === SigningMode::Parallel && $stages > 1) {
            throw InvalidEnvelopeSnapshot::parallelWithMultipleStages($stages);
        }

        return DB::transaction(function () use ($workspace, $snapshot, $createdBy, $set): Envelope {
            $envelope = new Envelope([
                'workspace_id' => $workspace->getKey(),
                'title' => $snapshot->title,
                'source_template_version_id' => $snapshot->sourceTemplateVersionId,
                'document_revision_id' => $snapshot->documentRevisionId,
                'document_sha256' => $snapshot->documentSha256,
                'field_schema' => $snapshot->canonicalFieldSchema(),
                'field_schema_sha256' => $snapshot->fieldSchemaSha256(),
                'render_settings' => $snapshot->renderSettings,
                'consent_policy_version' => $snapshot->consentPolicyVersion,
                'assurance_level' => $snapshot->assuranceLevel,
                'signing_mode' => $snapshot->signingMode,
                'state' => EnvelopeState::Draft,
                'version' => 1,
                'expiration_hours' => $snapshot->expirationHours,
                'field_term_roles' => $snapshot->fieldTermRoles->toStored(),
                'created_by' => $createdBy?->getKey(),
            ]);

            $envelope->save();

            // A single document keeps no rows: its set is the revision above (expand-only).
            if ($set->isMultiple()) {
                foreach ($set->entries as $entry) {
                    EnvelopeDocument::query()->create([
                        'envelope_id' => $envelope->getKey(),
                        'position' => $entry->position,
                        'document_revision_id' => $entry->revisionId,
                        'title' => $entry->title,
                        'sha256' => $entry->sha256,
                        'page_count' => $entry->pageCount,
                        'first_page' => $entry->firstPage,
                    ]);
                }
            }

            foreach ($snapshot->fieldSchema->recipients as $recipient) {
                $this->createRecipient($envelope, $snapshot, $recipient);
            }

            $this->sink->record($envelope, EnvelopeEvent::Created, [
                'title' => $envelope->title,
                'signing_mode' => $envelope->signing_mode->value,
                'assurance_level' => $envelope->assurance_level->value,
                'document_sha256' => $envelope->document_sha256,
                'documents' => $set->count(),
                'field_schema_sha256' => $envelope->field_schema_sha256,
                'recipients' => count($snapshot->fieldSchema->recipients),
            ]);

            return $envelope->load('recipients');
        });
    }

    /**
     * Convenience for callers that hold the snapshot as an array — the templates module and
     * both HTTP surfaces do.
     *
     * @param  array<string, mixed>  $snapshot
     *
     * @throws InvalidEnvelopeSnapshot
     */
    public function fromArray(Workspace $workspace, array $snapshot, ?User $createdBy = null): Envelope
    {
        return $this->fromSnapshot($workspace, EnvelopeSourceSnapshot::fromArray($snapshot), $createdBy);
    }

    /**
     * The snapshot's documents as a set, each member checked as the first one always was: it
     * exists, it is this workspace's, and it has a known page count. Within the set's limits,
     * including its page limit.
     *
     * @throws InvalidEnvelopeSnapshot
     */
    private function documentSet(Workspace $workspace, DocumentRevision $first, EnvelopeSourceSnapshot $snapshot): DocumentSet
    {
        $revisions = [$first];

        foreach ($snapshot->additionalDocumentRevisionIds as $id) {
            $revision = DocumentRevision::query()->with('document')->find($id);

            if ($revision === null) {
                throw InvalidEnvelopeSnapshot::unknownDocumentRevision($id);
            }

            if ($revision->document?->workspace_id !== $workspace->getKey()) {
                throw InvalidEnvelopeSnapshot::documentNotInWorkspace($id);
            }

            $revisions[] = $revision;
        }

        if (count($revisions) === 1) {
            return self::withinPageLimit(DocumentSet::of([[
                'revision_id' => (int) $first->getKey(),
                'title' => (string) ($first->document?->title ?? $snapshot->title),
                'sha256' => $first->sha256,
                'page_count' => max(1, (int) $first->page_count),
            ]]));
        }

        $bytes = 0;
        $members = [];

        foreach ($revisions as $revision) {
            if ($revision->page_count === null || $revision->page_count < 1) {
                throw InvalidEnvelopeSnapshot::invalidProperty(
                    'additional_document_revision_ids',
                    'document revision '.$revision->getKey().' has no known page count, so its fields cannot be placed in a set.',
                );
            }

            $bytes += (int) $revision->bytes;
            $members[] = [
                'revision_id' => (int) $revision->getKey(),
                'title' => (string) ($revision->document?->title ?? ''),
                'sha256' => $revision->sha256,
                'page_count' => (int) $revision->page_count,
            ];
        }

        if ($bytes > DocumentSet::MAX_TOTAL_BYTES) {
            throw InvalidEnvelopeSnapshot::invalidProperty(
                'additional_document_revision_ids',
                'a document set is at most '.intdiv(DocumentSet::MAX_TOTAL_BYTES, 1024 * 1024).' MB, and this one is larger.',
            );
        }

        return self::withinPageLimit(DocumentSet::of($members));
    }

    /**
     * The set's page limit (issue #298), for a set of one as for any other. Every envelope is
     * created here, so this is where every sender is refused before anyone is invited; nothing
     * after creation checks it again.
     *
     * @throws InvalidEnvelopeSnapshot
     */
    private static function withinPageLimit(DocumentSet $set): DocumentSet
    {
        if ($set->totalPages() > DocumentSet::maxPages()) {
            throw InvalidEnvelopeSnapshot::tooManyPages($set->totalPages(), DocumentSet::maxPages());
        }

        return $set;
    }

    private function createRecipient(
        Envelope $envelope,
        EnvelopeSourceSnapshot $snapshot,
        SchemaRecipient $recipient,
    ): EnvelopeRecipient {
        // A cc recipient sits outside `signing_order` (schema 1.2) and is never staged: stage 0
        // and `copied` from the start, so no release ever reaches them (issue #169). For
        // everyone else the stage is guaranteed non-null: `recipient_not_in_signing_order` is
        // a validation error the schema importer already raises, and the snapshot re-imported
        // the document.
        $copied = $recipient->designation === RecipientDesignation::Cc;
        $stage = $copied ? 0 : ($snapshot->fieldSchema->stageOf($recipient->id) ?? 1);

        return EnvelopeRecipient::query()->create([
            'envelope_id' => $envelope->getKey(),
            'schema_recipient_id' => $recipient->id,
            'designation' => $recipient->designation,
            'name' => $recipient->name,
            'email' => $recipient->email,
            'order_index' => $stage,
            'state' => $copied ? RecipientState::Copied : RecipientState::Pending,
            'version' => 1,
            // A copy of who this party was when the envelope was created. The schema is
            // immutable; the person behind it is not, and evidence has to record the former.
            'identity_snapshot' => [
                'source' => 'field_schema',
                'schema_recipient_id' => $recipient->id,
                'name' => $recipient->name,
                'email' => $recipient->email,
                'role' => $recipient->role,
                'designation' => $recipient->designation->value,
            ],
        ]);
    }
}

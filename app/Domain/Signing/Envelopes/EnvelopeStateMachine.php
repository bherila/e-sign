<?php

declare(strict_types=1);

namespace App\Domain\Signing\Envelopes;

use App\Domain\Preparation\Anchoring\AnchorDocumentUnavailable;
use App\Domain\Preparation\Anchoring\AnchorOmission;
use App\Domain\Preparation\Anchoring\AnchorResolutionDefect;
use App\Domain\Preparation\Anchoring\AnchorResolutionFailed;
use App\Domain\Preparation\Anchoring\AnchorResolutionOutcome;
use App\Domain\Preparation\Documents\DocumentSet;
use App\Domain\Preparation\Documents\DocumentSetEntry;
use App\Domain\Preparation\Documents\Models\DocumentRevision;
use App\Domain\Preparation\Schema\FieldDefinition;
use App\Domain\Preparation\Schema\FieldSchemaDocument;
use App\Domain\Preparation\Schema\RecipientDesignation;
use App\Domain\Signing\Capture\ConsentPolicy;
use App\Domain\Signing\Contracts\AnchorResolution;
use App\Domain\Signing\Contracts\AssurancePolicyCheck;
use App\Domain\Signing\Contracts\EnvelopeEventSink;
use App\Domain\Signing\Exceptions\ConsentMismatch;
use App\Domain\Signing\Exceptions\ContactCorrectionRefused;
use App\Domain\Signing\Exceptions\DeclineNotAllowed;
use App\Domain\Signing\Exceptions\DocumentSetChangeRejected;
use App\Domain\Signing\Exceptions\FieldSubmissionRejected;
use App\Domain\Signing\Exceptions\IllegalTransition;
use App\Domain\Signing\Exceptions\MissingArtifactReference;
use App\Domain\Signing\Exceptions\RecipientNotEligible;
use App\Domain\Signing\Exceptions\RequiredFieldsMissing;
use App\Domain\Signing\Exceptions\SendPreconditionsFailed;
use App\Domain\Signing\Exceptions\StaleEnvelope;
use App\Domain\Signing\Exceptions\StaleReview;
use App\Domain\Signing\Fields\CanonicalValue;
use App\Domain\Signing\Fields\FieldMateriality;
use App\Domain\Signing\Fields\FieldValueValidator;
use App\Domain\Signing\Fields\MaterialValues;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeDocument;
use App\Domain\Signing\Models\EnvelopeFieldValue;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Models\RecipientAttestation;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The single authority over an envelope's lifecycle.
 *
 * AGENTS.md: "One state machine. The Firma facade and the native API call the same domain
 * services. Never put signing rules in a compatibility controller." Every rule about who may
 * act, when, and what it means lives here, so the two HTTP surfaces and the guest signing UI
 * are translations rather than three implementations that drift.
 *
 * ## How a transition is made safe
 *
 * Every method that changes anything does the same four things, in the same order:
 *
 * 1. Open a transaction.
 * 2. Re-read the row with `lockForUpdate()`.
 * 3. Check the caller's expected `version` against the row's, then check the transition is
 *    legal from the state it actually holds.
 * 4. Write with `UPDATE ... WHERE version = <expected>` and assert exactly one row changed.
 *
 * Steps 2 and 4 look redundant and are not. `lockForUpdate()` compiles to nothing on SQLite
 * (`SQLiteGrammar::compileLock()` returns an empty string), so on the development and test
 * engine the version predicate is the *only* thing standing between two callers; on MySQL
 * and MariaDB the lock serialises them and the predicate confirms it. Writing the guard so
 * that it holds without the lock is what makes the same code correct on all three engines,
 * which is the portability requirement in docs/adr/0002-supported-databases.md. That is also
 * why the races are testable without threads: two model instances read the same version, and
 * whichever writes second finds no row to update.
 *
 * Losing the compare-and-swap raises {@see StaleEnvelope} (or {@see StaleReview} for an
 * acceptance, which is the same failure with a meaning attached). Exactly one of two racing
 * callers wins, and the loser is never told it succeeded — docs/ARCHITECTURE.md invariant 6.
 *
 * ## Events
 *
 * The sink is called inside the transaction, so an event and the change it describes commit
 * or roll back together. See {@see EnvelopeEventSink} for why an implementation must be a
 * database write and nothing else.
 *
 * ## Not here
 *
 * Recipient credentials and sessions are issue #25; signature capture and consent rendering
 * are #26; rendering, sealing, validating and publishing the artifact are #28. This module
 * takes a `sessionRef` it does not interpret, a captured value it does not adopt, and an
 * `artifactRef` it cannot verify, and it refuses to pretend otherwise — `markCompleted()`
 * exists precisely so that completion is something the finalizer asserts after the fact.
 */
final readonly class EnvelopeStateMachine
{
    /**
     * The whole transition table, in one place.
     *
     * Keyed by transition, valued by the states it may be applied from. Anything not listed
     * is illegal; docs/signing/state-machine.md renders this for humans and a test asserts
     * the two agree.
     *
     * @var array<string, list<string>>
     */
    public const TRANSITIONS = [
        'send' => ['draft'],
        'update' => ['draft'],
        'correct_contact' => ['sent', 'in_progress'],
        'change_documents' => ['draft'],
        'submit_values' => ['sent', 'in_progress'],
        'set_sender_values' => ['draft', 'sent', 'in_progress'],
        'accept' => ['sent', 'in_progress'],
        'decline' => ['sent', 'in_progress'],
        'cancel' => ['draft', 'sent', 'in_progress'],
        'expire' => ['sent', 'in_progress'],
        'freeze_for_parallel' => ['sent', 'in_progress'],
        'mark_completed' => ['finalizing'],
        'mark_finalization_failed' => ['finalizing'],
        'retry_finalization' => ['finalization_failed'],
    ];

    /** Firma caps its cancellation reason at 500 characters; the column matches. */
    public const MAX_REASON_LENGTH = 500;

    /** The artifact_ref column's width. Refused rather than truncated: half a key finds nothing. */
    public const MAX_ARTIFACT_REF_LENGTH = 512;

    public function __construct(
        private EnvelopeEventSink $sink,
        private AssurancePolicyCheck $assurance,
        private AnchorResolution $anchors,
        private SignerButtons $buttons = new SignerButtons,
    ) {}

    /**
     * Issue the invitations: validate everything that can still be fixed, then release the
     * first stage.
     *
     * This is the last cheap moment. After it, correcting material content means a new
     * envelope and renewed signatures (docs/ARCHITECTURE.md invariant 4), so the gate is
     * strict and reports every problem at once ({@see SendPreconditionsFailed}).
     *
     * In parallel mode the content freezes here rather than at the first acceptance, because
     * docs/HANDOFF.md section 6 requires that all material values be collected before anyone
     * can assent: two people must never accept materially different text because a third
     * edited a shared field between them.
     *
     * Send is also where anchors are authoritatively resolved: an envelope does not have to come
     * from a template, so no earlier step is guaranteed to have placed its fields. An anchor that
     * cannot be placed is reported with every other send problem; a document that cannot be read,
     * or a resolver that contradicts itself, is a server failure and leaves as itself.
     *
     * @throws IllegalTransition|SendPreconditionsFailed|StaleEnvelope|AnchorDocumentUnavailable|AnchorResolutionDefect
     */
    public function send(Envelope $envelope, ?int $expectedVersion = null): TransitionResult
    {
        // Outside the transaction on purpose. Resolving an anchor means reading a document object
        // and parsing its content streams, which is orders of magnitude slower than anything else
        // send() does, and doing it under `lockForUpdate()` would hold the envelope row for the
        // length of a PDF parse. It is confirmed against the locked row below.
        /** @var list<array{code: string, message: string}> $anchorProblems */
        $anchorProblems = [];
        $prepared = $envelope->state === EnvelopeState::Draft
            ? $this->resolveAnchors($envelope, $anchorProblems)
            // Not a draft as far as the caller's copy knows, so `assertLegal()` is about to refuse
            // this anyway and there is no point parsing a PDF to find that out. If the copy is
            // wrong, the version compare-and-swap refuses it instead.
            : AnchorResolutionOutcome::unchanged($envelope->fieldSchema());

        return $this->withLockedEnvelope(
            $envelope,
            $expectedVersion,
            function (Envelope $locked) use ($envelope, $prepared, $anchorProblems): TransitionResult {
                $from = $this->assertLegal('send', $locked);
                $this->copyCcRecipients($locked);

                // Anchors first: the gate below reasons about the field set that will actually be
                // sent, which is the resolved one. A field whose optional anchor was absent is gone
                // by then, and a field that could not be placed is reported alongside every other
                // reason this envelope is not ready.
                $resolution = $this->resolutionFor($locked, $prepared, $anchorProblems);
                $this->assertSendable($locked, $resolution->schema, $anchorProblems);

                $now = CarbonImmutable::now();
                $changes = [
                    'state' => EnvelopeState::Sent->value,
                    'sent_at' => $now,
                    'expires_at' => $locked->expiration_hours === null
                        ? null
                        : $now->addHours($locked->expiration_hours),
                ];

                if ($locked->signing_mode->freezesAtSend()) {
                    $changes['content_frozen_at'] = $now;
                }

                $changes += $this->resolvedSchemaChanges($resolution);

                $this->commitEnvelope($locked, $changes);
                $this->discardOmittedValues($locked, $resolution);

                if ($locked->signing_mode->freezesAtSend()) {
                    $this->stampMaterialValuesFrozen($locked, $now);
                    $this->activateAllPending($locked, $now);
                } else {
                    $this->activateStage($locked, $this->firstPendingStage($locked) ?? 1, $now);
                }

                $this->sink->record($locked, EnvelopeEvent::Sent, [
                    'expires_at' => $locked->expires_at?->toIso8601String(),
                    'signing_mode' => $locked->signing_mode->value,
                    'content_frozen' => $locked->isContentFrozen(),
                    'field_schema_sha256' => $locked->field_schema_sha256,
                    'anchors_resolved' => count($resolution->resolved),
                    'anchor_fields_omitted' => $resolution->omissionsToArray(),
                ]);

                $this->syncBack($envelope, $locked);

                return new TransitionResult($locked, $from, $locked->state, [EnvelopeEvent::Sent]);
            },
        );
    }

    /**
     * Freeze every material value so nobody can change the agreement's content.
     *
     * Applied automatically by {@see send()} in parallel mode. Exposed because the freeze is
     * a fact worth being able to state and assert on its own, and because a workflow that
     * decides mid-flight to stop accepting material edits should not have to fake an
     * acceptance to do it. Idempotent: an already-frozen envelope is returned unchanged
     * rather than re-stamped, so a second call cannot move a freeze time that evidence
     * refers to.
     *
     * @throws IllegalTransition|StaleEnvelope
     */
    public function freezeForParallel(Envelope $envelope, ?int $expectedVersion = null): TransitionResult
    {
        return $this->withLockedEnvelope(
            $envelope,
            $expectedVersion,
            function (Envelope $locked) use ($envelope): TransitionResult {
                $from = $this->assertLegal('freeze_for_parallel', $locked);

                if ($locked->isContentFrozen()) {
                    $this->syncBack($envelope, $locked);

                    return new TransitionResult($locked, $from, $from);
                }

                $now = CarbonImmutable::now();
                $this->commitEnvelope($locked, ['content_frozen_at' => $now]);
                $this->stampMaterialValuesFrozen($locked, $now);
                $this->syncBack($envelope, $locked);

                return new TransitionResult($locked, $from, $locked->state);
            },
        );
    }

    /**
     * Record values a recipient completed themselves.
     *
     * Enforces docs/ARCHITECTURE.md invariant 1 (their own fields, only while eligible) and
     * the second half of invariant 4 (after the freeze, only signer-specific fields, and only
     * from someone who has not signed — which an `active` recipient by definition has not).
     *
     * `$reviewed` is what the submitting page displayed. When it is given, it is compared with
     * the locked envelope before anything is written, and a page showing superseded terms is
     * refused with {@see StaleReview} — the same refusal an acceptance gets. That matters
     * because the result hands back the envelope's current digest and version, which the page
     * carries into its acceptance: answering a stale page with them would let it adopt a
     * review of text it never displayed. The guest signing page always passes it.
     *
     * `$clear` lists fields whose stored value is removed: the explicit form of "I emptied this
     * box", because `null` is not a value ({@see FieldValueValidator}). A clear is held to every
     * rule a value is — the field is the recipient's own, writable, not frozen, and the review
     * is current — and to one more: a required field cannot be cleared, because the box would
     * be empty and the acceptance would refuse it; saying so here is saying it where the signer
     * can still do something about it. Removing a value is a change like writing one, so it
     * advances the version and, for a material field, the digest (which omits absent fields,
     * so a cleared field and a never-filled one hash alike). Clearing a field that holds
     * nothing changes nothing and does not advance the version.
     *
     * @param  array<string, mixed>  $values  Schema field id => value.
     * @param  list<string>  $clear  Schema field ids whose stored value is removed.
     *
     * @throws IllegalTransition|RecipientNotEligible|FieldSubmissionRejected|StaleEnvelope|StaleReview
     */
    public function submitValues(
        EnvelopeRecipient $recipient,
        array $values,
        ?int $expectedEnvelopeVersion = null,
        ?ReviewedContent $reviewed = null,
        array $clear = [],
    ): ValueSubmissionResult {
        $envelope = $recipient->envelope()->firstOrFail();

        return $this->withLockedEnvelope(
            $envelope,
            $expectedEnvelopeVersion,
            function (Envelope $locked) use ($recipient, $values, $reviewed, $clear): ValueSubmissionResult {
                $this->assertLegal('submit_values', $locked);
                $lockedRecipient = $this->lockRecipient($recipient);

                if ($lockedRecipient->state !== RecipientState::Active) {
                    throw RecipientNotEligible::notActive($lockedRecipient, 'submit values');
                }

                $this->assertContactUnchanged($lockedRecipient, $recipient, 'submit values');

                if ($reviewed !== null) {
                    $this->assertReviewCurrent($locked, $reviewed);
                }

                $written = [];

                foreach ($values as $fieldId => $value) {
                    $field = $this->assertRecipientMaySubmit($locked, $lockedRecipient, (string) $fieldId);
                    $this->writeValue(
                        $locked,
                        $field,
                        FieldValueValidator::normalize($field, $value),
                        ValueSource::Recipient,
                        $lockedRecipient->getKey(),
                    );
                    $written[] = $field->id;
                }

                $acknowledged = $written;
                $removed = [];

                foreach (array_values(array_unique(array_map('strval', $clear))) as $fieldId) {
                    if (array_key_exists($fieldId, $values)) {
                        throw FieldSubmissionRejected::invalidValue(
                            $fieldId,
                            'a field cannot be given a value and cleared in the same submission.',
                        );
                    }

                    $field = $this->assertRecipientMaySubmit($locked, $lockedRecipient, $fieldId);

                    if ($field->required) {
                        throw FieldSubmissionRejected::required($fieldId);
                    }

                    if ($this->removeValue($locked, $field)) {
                        $removed[] = $field->id;
                    }

                    $acknowledged[] = $field->id;
                }

                // A submission that changed something advances the envelope: the version bump
                // is what makes an earlier review stale, and `sent` stops being accurate the
                // moment somebody acts. A submission that changed nothing (including a clear
                // of a field that held nothing) is not a transition, and bumping the version
                // for it would invalidate everybody else's review for no reason.
                if ($written !== [] || $removed !== []) {
                    $changes = [];

                    if ($locked->state === EnvelopeState::Sent) {
                        $changes['state'] = EnvelopeState::InProgress->value;
                    }

                    $this->commitEnvelope($locked, $changes);
                }

                $this->syncBack($recipient, $lockedRecipient);

                return new ValueSubmissionResult(
                    $locked,
                    $acknowledged,
                    MaterialValues::forEnvelope($locked),
                    $locked->version,
                    $removed,
                );
            },
        );
    }

    /**
     * Record values the sending workspace supplied: prefills, and corrections made while the
     * content is still open.
     *
     * A sender may fill a read-only field — that is what read-only means, and the fixture
     * schema prefills a printed name that way. A sender may never supply a signature or
     * initials, which is signing on somebody else's behalf, and never a service-supplied
     * field, which would let the sender state when a recipient signed.
     *
     * Nor may a sender touch anything belonging to a recipient who has already attested. A
     * signer-specific field is deliberately outside the material digest, so that recipient's
     * attestation cannot detect a change to it: without this guard the sender could rewrite
     * a signed party's printed name, title, or company while a later signer was still
     * outstanding, and #28 would render values nobody agreed to. `submitValues()` gets the
     * same rule for free, because only an `active` recipient reaches it.
     *
     * @param  array<string, mixed>  $values  Schema field id => value.
     *
     * @throws IllegalTransition|FieldSubmissionRejected|StaleEnvelope
     */
    /**
     * Correct the name or address of draft recipients (S-5).
     *
     * A draft's parties may be corrected before anyone has been written to; after send, the
     * narrower correctRecipientContact() (`correct_contact`) handles one recipient who has not
     * acted, and the delivery module withdraws what the old address was given. The
     * check that this is still a draft is made **under the envelope lock**, and each row is
     * written through the recipient compare-and-swap, so a correction racing a send either
     * lands before it (and the invitation goes to the corrected address) or is refused after
     * it. It can no longer rewrite an address, or the identity snapshot, after the invitation
     * was scheduled. The envelope's version advances when anything changed, so a reader holding
     * the old view loses its own compare-and-swap.
     *
     * Lock order is envelope, then recipient, as everywhere else in this class.
     *
     * @param  array<string, array{name: string, email: string}>  $corrections  Keyed by schema recipient id.
     * @return list<string> The schema recipient ids that actually changed.
     *
     * @throws IllegalTransition|StaleEnvelope
     */
    public function correctRecipients(Envelope $envelope, array $corrections, ?int $expectedVersion = null): array
    {
        return $this->withLockedEnvelope(
            $envelope,
            $expectedVersion,
            function (Envelope $locked) use ($envelope, $corrections): array {
                $this->assertLegal('update', $locked);

                $changed = [];

                foreach (EnvelopeRecipient::query()->where('envelope_id', $locked->getKey())->orderBy('id')->get() as $row) {
                    $correction = $corrections[$row->schema_recipient_id] ?? null;

                    if ($correction === null) {
                        continue;
                    }

                    $lockedRow = $this->lockRecipient($row);

                    if ($correction['name'] === $lockedRow->name && $correction['email'] === $lockedRow->email) {
                        continue;
                    }

                    // The snapshot records who this party was, so it is corrected with them rather
                    // than left describing the address the invitation is no longer going to.
                    $snapshot = array_replace($lockedRow->identity_snapshot ?? [], [
                        'name' => $correction['name'],
                        'email' => $correction['email'],
                    ]);

                    $this->commitRecipient($lockedRow, [
                        'name' => $correction['name'],
                        'email' => $correction['email'],
                        'identity_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    ]);

                    $changed[] = $lockedRow->schema_recipient_id;
                }

                if ($changed !== []) {
                    $this->commitEnvelope($locked, []);
                    $this->syncBack($envelope, $locked);
                }

                return $changed;
            },
        );
    }

    /**
     * Rename a draft (`update`, drafts only).
     *
     * The title is what invitations and the completion report call the agreement, not part of
     * what anyone assents to, and it is not a snapshot column; but once an invitation has gone
     * out it names the agreement in someone's inbox, so it is corrected only while the envelope
     * is a draft. The state check is made under the envelope lock, so a rename racing a send
     * lands before it or is refused after it.
     *
     * @return bool Whether the title changed.
     *
     * @throws IllegalTransition|StaleEnvelope
     */
    public function retitle(Envelope $envelope, string $title, ?int $expectedVersion = null): bool
    {
        return $this->withLockedEnvelope(
            $envelope,
            $expectedVersion,
            function (Envelope $locked) use ($envelope, $title): bool {
                $this->assertLegal('update', $locked);

                if ($locked->title === $title) {
                    return false;
                }

                $this->commitEnvelope($locked, ['title' => $title]);
                $this->syncBack($envelope, $locked);

                return true;
            },
        );
    }

    /**
     * Correct the name or address of one recipient after send, before they have acted.
     *
     * The draft path above is `update`; this is the narrower one for an agreement that is
     * already out, which exists because the commonest reason an invitation bounces is a typo in
     * the address, and "cancel and start again" throws away every signature already collected.
     *
     * Only a recipient who has not acted: `pending` (their stage has not been reached, so nothing
     * has been sent to them) or `active` (invited, and not yet signed or declined). Never a cc
     * recipient. An address may not change once the recipient has submitted field values: those
     * came from whoever held the old link (ContactCorrectionRefused).
     *
     * This only rewrites the row, under the envelope lock and through the recipient
     * compare-and-swap, exactly as `update` does. Withdrawing what the old address was given and
     * writing to the new one is the caller's: App\Domain\Delivery\Events\RecipientContactCorrector.
     *
     * @return array{name: bool, email: bool} What actually changed.
     *
     * @throws IllegalTransition|StaleEnvelope|ContactCorrectionRefused
     */
    public function correctRecipientContact(
        EnvelopeRecipient $recipient,
        string $name,
        string $email,
        ?int $expectedVersion = null,
    ): array {
        $envelope = $recipient->envelope;

        return $this->withLockedEnvelope(
            $envelope,
            $expectedVersion,
            function (Envelope $locked) use ($envelope, $recipient, $name, $email): array {
                $this->assertLegal('correct_contact', $locked);

                $lockedRow = $this->lockRecipient($recipient);

                if ($lockedRow->envelope_id !== $locked->getKey()) {
                    throw (new ModelNotFoundException)->setModel(EnvelopeRecipient::class, [$recipient->getKey()]);
                }

                if ($lockedRow->designation === RecipientDesignation::Cc || $lockedRow->state === RecipientState::Copied) {
                    throw ContactCorrectionRefused::copyRecipient();
                }

                if (! in_array($lockedRow->state, [RecipientState::Pending, RecipientState::Active], true)) {
                    throw ContactCorrectionRefused::alreadyActed();
                }

                $changed = [
                    'name' => $name !== $lockedRow->name,
                    'email' => mb_strtolower($email) !== mb_strtolower((string) $lockedRow->email),
                ];

                // A change of case only is still written (the sender asked for it), but it is not
                // a different mailbox, so it withdraws nothing and refuses nothing.
                if (! $changed['name'] && ! $changed['email'] && $email === $lockedRow->email) {
                    return $changed;
                }

                if ($changed['email'] && EnvelopeFieldValue::query()
                    ->where('recipient_id', $lockedRow->getKey())
                    ->where('set_by', ValueSource::Recipient->value)
                    ->exists()) {
                    throw ContactCorrectionRefused::valuesSubmitted();
                }

                $snapshot = array_replace($lockedRow->identity_snapshot ?? [], [
                    'name' => $name,
                    'email' => $email,
                ]);

                $this->commitRecipient($lockedRow, [
                    'name' => $name,
                    'email' => $email,
                    'identity_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    // A view from the old mailbox was not this recipient's. Cleared, so the
                    // corrected address's first session is published as their view.
                    ...($changed['email'] ? ['viewed_at' => null] : []),
                ]);

                $this->commitEnvelope($locked, []);
                $this->syncBack($envelope, $locked);
                $this->syncBack($recipient, $lockedRow);

                return $changed;
            },
        );
    }

    /**
     * Change a draft's document set (issue #182): add, reorder, replace, rename or remove one.
     *
     * Draft only. Nobody has been invited, so nobody has reviewed anything: docs/HANDOFF.md
     * section 6 invariant 4 freezes content at the first acceptance, and before send this is the
     * last cheap moment to change it, exactly as it is for prefills and recipients. After send
     * the transition is illegal and the surfaces answer that the set is locked.
     *
     * The change is computed from the set **as locked**, so two concurrent edits cannot both
     * apply to the set they each read: the second either sees the first's result or loses the
     * compare-and-swap. Everything that moves commits in one statement with the version: the set's
     * rows, the first document, the digest an acceptance will bind, the copied field schema with
     * each field carried to its page's new absolute number, and the two set counters. A field on a
     * page the change removes refuses the change; nothing is moved, dropped or guessed.
     *
     * `envelopes.document_revision_id`, `document_sha256` and `field_schema` are snapshot columns
     * that the model refuses to change through an ordinary save. This is the one reviewed path,
     * like anchor resolution at send: a query-builder compare-and-swap under the envelope lock, on
     * a draft.
     *
     * @param  Closure(DocumentSet): DocumentSetChange  $change
     *
     * @throws IllegalTransition|StaleEnvelope|DocumentSetChangeRejected
     */
    public function changeDocumentSet(Envelope $envelope, Closure $change, ?int $expectedVersion = null): DocumentSetChange
    {
        return $this->withLockedEnvelope(
            $envelope,
            $expectedVersion,
            function (Envelope $locked) use ($envelope, $change): DocumentSetChange {
                $this->assertLegal('change_documents', $locked);

                $current = $locked->documentSet();
                $result = $change($current);
                $next = DocumentSet::of(array_map(static fn (array $member): array => [
                    'revision_id' => $member['revision_id'],
                    'title' => $member['title'],
                    'sha256' => $member['sha256'],
                    'page_count' => $member['page_count'],
                    'public_id' => $member['public_id'],
                ], $result->members));

                $this->assertSetWithinLimits($locked, $current, $next);

                $schemaChanges = $this->schemaFollowingPages($locked, $result);

                // Rows are replaced wholesale: positions are unique per envelope, so moving them
                // in place would collide midway. Each keeps its public id, which is the
                // document_id a caller holds, and a new document is given one.
                EnvelopeDocument::query()->where('envelope_id', $locked->getKey())->delete();

                foreach ($next->entries as $entry) {
                    (new EnvelopeDocument)->forceFill([
                        'public_id' => $entry->publicId ?? (string) Str::ulid(),
                        'envelope_id' => $locked->getKey(),
                        'position' => $entry->position,
                        'document_revision_id' => $entry->revisionId,
                        'title' => $entry->title,
                        'sha256' => $entry->sha256,
                        'page_count' => $entry->pageCount,
                        'first_page' => $entry->firstPage,
                    ])->save();
                }

                $this->commitEnvelope($locked, [
                    'document_revision_id' => $next->first()->revisionId,
                    'document_sha256' => $next->digest(),
                    'documents_version' => $locked->documents_version + 1,
                    'documents_layout_version' => $locked->documents_layout_version + ($result->layoutChanged ? 1 : 0),
                    ...$schemaChanges,
                ]);

                $this->syncBack($envelope, $locked);

                return $result;
            },
        );
    }

    public function setSenderValues(
        Envelope $envelope,
        array $values,
        ?int $expectedVersion = null,
    ): ValueSubmissionResult {
        return $this->withLockedEnvelope(
            $envelope,
            $expectedVersion,
            function (Envelope $locked) use ($envelope, $values): ValueSubmissionResult {
                $this->assertLegal('set_sender_values', $locked);

                $schema = $locked->fieldSchema();
                $written = [];

                foreach ($values as $fieldId => $value) {
                    $fieldId = (string) $fieldId;
                    $field = $schema->field($fieldId);

                    if ($field === null) {
                        throw FieldSubmissionRejected::unknownField($fieldId);
                    }

                    if (FieldMateriality::isServiceSupplied($field->type)) {
                        throw FieldSubmissionRejected::serviceSupplied($fieldId);
                    }

                    if ($field->type->capturesMark()) {
                        throw FieldSubmissionRejected::requiresRecipient($fieldId);
                    }

                    // Once content is frozen, a sender is exactly as constrained as a
                    // signer: the material text is what people are agreeing to.
                    if ($locked->isContentFrozen() && FieldMateriality::isMaterial($field->type)) {
                        throw FieldSubmissionRejected::frozen($fieldId);
                    }

                    $owner = $this->ownerOf($locked, $field);

                    if ($owner !== null && $owner->state->hasAttested()) {
                        throw FieldSubmissionRejected::ownerHasSigned($fieldId, $field->recipientId);
                    }

                    $this->writeValue(
                        $locked,
                        $field,
                        FieldValueValidator::normalize($field, $value),
                        ValueSource::Sender,
                        $owner?->getKey(),
                    );
                    $written[] = $field->id;
                }

                if ($written !== []) {
                    $this->commitEnvelope($locked, []);
                }

                $this->syncBack($envelope, $locked);

                return new ValueSubmissionResult(
                    $locked,
                    $written,
                    MaterialValues::forEnvelope($locked),
                    $locked->version,
                );
            },
        );
    }

    /**
     * Take one recipient's assent and write the attestation that is that assent.
     *
     * The order of the checks is the design. The idempotency lookup runs *first*, because a
     * retried acceptance necessarily arrives against a version its own predecessor moved; if
     * the staleness check ran first, every retry would be refused as stale and invariant 7
     * would be unimplementable. Only once the request is known to be new does the version
     * compare-and-swap decide the race, and only then are consent, eligibility, required
     * fields, and the reviewed material digest checked.
     *
     * The first acceptance on an envelope freezes its content (invariant 4). When the last
     * outstanding recipient signs, the envelope moves to `finalizing` — never straight to
     * `completed`, which is the finalizer's assertion after a validated artifact exists.
     *
     * @throws IllegalTransition|RecipientNotEligible|ConsentMismatch|RequiredFieldsMissing|StaleReview
     */
    public function accept(EnvelopeRecipient $recipient, AcceptanceRequest $request): AcceptanceResult
    {
        $envelope = $recipient->envelope()->firstOrFail();

        return DB::transaction(function () use ($envelope, $recipient, $request): AcceptanceResult {
            $locked = $this->lockEnvelope($envelope);

            $replay = RecipientAttestation::query()
                ->where('recipient_id', $recipient->getKey())
                ->where('session_ref', $request->sessionRef)
                ->first();

            if ($replay !== null) {
                return $this->replayAcceptance($locked, $recipient, $replay, $request);
            }

            if ($locked->version !== $request->reviewedEnvelopeVersion) {
                throw StaleReview::envelopeVersionMoved($request->reviewedEnvelopeVersion, $locked->version);
            }

            $from = $this->assertLegal('accept', $locked);

            if ($request->consentPolicyVersion !== $locked->consent_policy_version) {
                throw new ConsentMismatch($request->consentPolicyVersion, $locked->consent_policy_version);
            }

            $lockedRecipient = $this->lockRecipient($recipient);

            if ($lockedRecipient->state !== RecipientState::Active) {
                throw RecipientNotEligible::notActive($lockedRecipient, 'accept');
            }

            $this->assertContactUnchanged($lockedRecipient, $recipient, 'accept');

            $this->assertRequiredFieldsComplete($locked, $lockedRecipient);

            $material = MaterialValues::forEnvelope($locked);

            if ($material !== $request->reviewedMaterialSha256) {
                throw StaleReview::materialValuesMoved($request->reviewedMaterialSha256, $material);
            }

            $now = CarbonImmutable::now()->utc()->startOfSecond();
            $attestation = $this->writeAttestation($locked, $lockedRecipient, $request, $material, $now);

            $this->commitRecipient($lockedRecipient, [
                'state' => RecipientState::Signed->value,
                'signed_at' => $now,
            ]);

            $changes = [];
            $freezingNow = ! $locked->isContentFrozen();

            if ($freezingNow) {
                $changes['content_frozen_at'] = $now;
            }

            $everyoneSigned = $this->outstandingRecipients($locked) === 0;
            $changes['state'] = $everyoneSigned
                ? EnvelopeState::Finalizing->value
                : EnvelopeState::InProgress->value;

            $this->commitEnvelope($locked, $changes);

            if ($freezingNow) {
                $this->stampMaterialValuesFrozen($locked, $now);
            }

            if (! $everyoneSigned && $this->activeRecipients($locked) === 0) {
                $nextStage = $this->firstPendingStage($locked);

                if ($nextStage !== null) {
                    $this->activateStage($locked, $nextStage, $now);
                }
            }

            $this->sink->record($locked, EnvelopeEvent::RecipientSigned, [
                'recipient' => $lockedRecipient->public_id,
                'schema_recipient_id' => $lockedRecipient->schema_recipient_id,
                'attestation' => $attestation->public_id,
                'attestation_sha256' => $attestation->attestation_sha256,
                'signed_at' => $now->toIso8601String(),
                // Every signer and approver has now signed. Not "the agreement is executed":
                // that is `signing_request.completed`, after the sealed PDF exists.
                'all_complete' => $everyoneSigned,
            ]);

            $this->syncBack($envelope, $locked);
            $this->syncBack($recipient, $lockedRecipient);

            return new AcceptanceResult(
                $locked,
                $lockedRecipient,
                $attestation,
                false,
                $from,
                $locked->state,
                [EnvelopeEvent::RecipientSigned],
            );
        });
    }

    /**
     * One recipient refuses, and the envelope is declined.
     *
     * A decline is terminal for the whole envelope rather than for one party: the remaining
     * signers are not asked to execute an agreement one of the parties has rejected.
     * Re-sending is a new envelope.
     *
     * @throws IllegalTransition|RecipientNotEligible|StaleEnvelope
     */
    public function decline(
        EnvelopeRecipient $recipient,
        ?string $reason = null,
        ?int $expectedEnvelopeVersion = null,
    ): TransitionResult {
        $reason = $this->reason($reason);
        $envelope = $recipient->envelope()->firstOrFail();

        return $this->withLockedEnvelope(
            $envelope,
            $expectedEnvelopeVersion,
            function (Envelope $locked) use ($envelope, $recipient, $reason): TransitionResult {
                $from = $this->assertLegal('decline', $locked);
                $lockedRecipient = $this->lockRecipient($recipient);

                if ($lockedRecipient->state !== RecipientState::Active) {
                    throw RecipientNotEligible::notActive($lockedRecipient, 'decline');
                }

                $this->assertContactUnchanged($lockedRecipient, $recipient, 'decline');

                // Read under the lock, from the locked row, so a sender who turned declining
                // off cannot be raced by a decline already in flight (issue #165).
                if (! $this->buttons->allowDecline($locked)) {
                    throw DeclineNotAllowed::on($locked);
                }

                $now = CarbonImmutable::now();

                $this->commitRecipient($lockedRecipient, [
                    'state' => RecipientState::Declined->value,
                    'declined_at' => $now,
                    'decline_reason' => $reason,
                ]);

                $this->commitEnvelope($locked, [
                    'state' => EnvelopeState::Declined->value,
                    'declined_at' => $now,
                ]);

                $this->sink->record($locked, EnvelopeEvent::RecipientDeclined, [
                    'recipient' => $lockedRecipient->public_id,
                    'schema_recipient_id' => $lockedRecipient->schema_recipient_id,
                    'reason' => $reason,
                ]);
                $this->sink->record($locked, EnvelopeEvent::Declined, [
                    'declined_by' => $lockedRecipient->public_id,
                    'reason' => $reason,
                ]);

                $this->syncBack($envelope, $locked);
                $this->syncBack($recipient, $lockedRecipient);

                return new TransitionResult($locked, $from, $locked->state, [
                    EnvelopeEvent::RecipientDeclined,
                    EnvelopeEvent::Declined,
                ]);
            },
        );
    }

    /**
     * Withdraw the envelope.
     *
     * Legal from `draft`, `sent`, and `in_progress`, and from nowhere else. In particular not
     * from `finalizing`: at that point everybody has signed, and an artifact is being
     * produced from their acceptances. Cancelling then would either discard an executed
     * agreement or race the finalizer for the right to describe the same envelope, and the
     * compare-and-swap makes sure only one of those two ever happens.
     *
     * @throws IllegalTransition|StaleEnvelope
     */
    public function cancel(Envelope $envelope, ?string $reason = null, ?int $expectedVersion = null, bool $onlyIfUnsigned = false): TransitionResult
    {
        $reason = $this->reason($reason);

        return $this->withLockedEnvelope(
            $envelope,
            $expectedVersion,
            function (Envelope $locked) use ($envelope, $reason, $onlyIfUnsigned): TransitionResult {
                $from = $this->assertLegal('cancel', $locked);
                // Acceptance locks this same envelope first. Use a locking read for the
                // current recipients too, even inside an older repeatable-read transaction.
                if ($onlyIfUnsigned && ($from === EnvelopeState::Draft
                    || ($locked->expires_at !== null && $locked->expires_at->isPast())
                    || $locked->recipients()->lockForUpdate()->get()->contains(
                        static fn (EnvelopeRecipient $recipient): bool => $recipient->signed_at !== null || $recipient->state === RecipientState::Signed,
                    ))) {
                    throw IllegalTransition::envelope('cancel_if_unsigned', $from);
                }
                $now = CarbonImmutable::now();

                $this->commitEnvelope($locked, [
                    'state' => EnvelopeState::Cancelled->value,
                    'cancelled_at' => $now,
                    'cancel_reason' => $reason,
                ]);

                $this->sink->record($locked, EnvelopeEvent::Cancelled, [
                    'reason' => $reason,
                    'cancelled_from' => $from->value,
                ]);

                $this->syncBack($envelope, $locked);

                return new TransitionResult($locked, $from, $locked->state, [EnvelopeEvent::Cancelled]);
            },
        );
    }

    /**
     * Apply an expiry that has arrived.
     *
     * Refuses an envelope with no expiry or one that is not due yet: expiry is a fact about
     * the clock, and a caller that wants to stop an envelope early is withdrawing it, which
     * records a reason and says so.
     *
     * @throws IllegalTransition|StaleEnvelope
     */
    public function expire(Envelope $envelope, ?int $expectedVersion = null): TransitionResult
    {
        return $this->withLockedEnvelope(
            $envelope,
            $expectedVersion,
            function (Envelope $locked) use ($envelope): TransitionResult {
                $from = $this->assertLegal('expire', $locked);
                $now = CarbonImmutable::now();

                if ($locked->expires_at === null || $locked->expires_at->greaterThan($now)) {
                    throw IllegalTransition::expiryNotDue($locked->expires_at);
                }

                $this->commitEnvelope($locked, [
                    'state' => EnvelopeState::Expired->value,
                    'expired_at' => $now,
                ]);

                $this->sink->record($locked, EnvelopeEvent::Expired, [
                    'expired_at' => $now->toIso8601String(),
                    'expires_at' => $locked->expires_at?->toIso8601String(),
                ]);

                $this->syncBack($envelope, $locked);

                return new TransitionResult($locked, $from, $locked->state, [EnvelopeEvent::Expired]);
            },
        );
    }

    /**
     * The finalizer asserts that a validated, durably stored, retrievable artifact exists.
     *
     * This module cannot check that claim — it has no access to the bytes — so it enforces
     * the part it can: there is no completion without a reference to the thing that makes it
     * true (docs/ARCHITECTURE.md invariant 5). The completion event is published from here
     * and from nowhere else, which is why `signing_request.completed` is emitted later than
     * the profile's own timing and the capability matrix records that as intentional.
     *
     * @throws IllegalTransition|MissingArtifactReference|StaleEnvelope
     */
    public function markCompleted(
        Envelope $envelope,
        string $artifactRef,
        ?int $expectedVersion = null,
    ): TransitionResult {
        $artifactRef = trim($artifactRef);

        if ($artifactRef === '') {
            throw new MissingArtifactReference;
        }

        if (mb_strlen($artifactRef) > self::MAX_ARTIFACT_REF_LENGTH) {
            throw new InvalidArgumentException(
                'An artifact reference may be at most '.self::MAX_ARTIFACT_REF_LENGTH.' characters; '
                .mb_strlen($artifactRef).' given. Half a storage key resolves to nothing.',
            );
        }

        return $this->withLockedEnvelope(
            $envelope,
            $expectedVersion,
            function (Envelope $locked) use ($envelope, $artifactRef): TransitionResult {
                $from = $this->assertLegal('mark_completed', $locked);
                $now = CarbonImmutable::now();

                $this->commitEnvelope($locked, [
                    'state' => EnvelopeState::Completed->value,
                    'completed_at' => $now,
                    'artifact_ref' => $artifactRef,
                    'finalization_failure_reason' => null,
                ]);

                $this->sink->record($locked, EnvelopeEvent::Completed, [
                    'artifact_ref' => $locked->artifact_ref,
                    'completed_at' => $now->toIso8601String(),
                ]);

                $this->syncBack($envelope, $locked);

                return new TransitionResult($locked, $from, $locked->state, [EnvelopeEvent::Completed]);
            },
        );
    }

    /**
     * Finalization was attempted and did not produce a publishable artifact.
     *
     * The envelope stays visibly failed and never becomes completed. AGENTS.md: "A completion
     * event is published only after the final PDF is generated, validated, durably stored,
     * and retrievable." A failure that quietly looked like success would be the exact
     * opposite of that.
     *
     * @throws IllegalTransition|StaleEnvelope
     */
    public function markFinalizationFailed(
        Envelope $envelope,
        string $reason,
        ?int $expectedVersion = null,
    ): TransitionResult {
        $reason = $this->reason($reason) ?? 'Finalization failed for an unrecorded reason.';

        return $this->withLockedEnvelope(
            $envelope,
            $expectedVersion,
            function (Envelope $locked) use ($envelope, $reason): TransitionResult {
                $from = $this->assertLegal('mark_finalization_failed', $locked);

                $this->commitEnvelope($locked, [
                    'state' => EnvelopeState::FinalizationFailed->value,
                    'finalization_failure_reason' => $reason,
                ]);

                $this->sink->record($locked, EnvelopeEvent::FinalizationFailed, ['reason' => $reason]);
                $this->syncBack($envelope, $locked);

                return new TransitionResult($locked, $from, $locked->state, [EnvelopeEvent::FinalizationFailed]);
            },
        );
    }

    /**
     * Put a failed finalization back in the queue.
     *
     * The acceptances are untouched and remain valid: what failed was producing the artifact,
     * not the agreement. Retrying reuses the same immutable inputs, which is the property the
     * staged publication in docs/ARCHITECTURE.md depends on.
     *
     * @throws IllegalTransition|StaleEnvelope
     */
    public function retryFinalization(Envelope $envelope, ?int $expectedVersion = null): TransitionResult
    {
        return $this->withLockedEnvelope(
            $envelope,
            $expectedVersion,
            function (Envelope $locked) use ($envelope): TransitionResult {
                $from = $this->assertLegal('retry_finalization', $locked);

                $this->commitEnvelope($locked, [
                    'state' => EnvelopeState::Finalizing->value,
                    'finalization_failure_reason' => null,
                ]);

                $this->syncBack($envelope, $locked);

                return new TransitionResult($locked, $from, $locked->state);
            },
        );
    }

    /**
     * The digest a signing session must quote back when it accepts.
     *
     * Read outside a transition, so it is a snapshot of this instant and nothing more. That
     * is exactly right: the recipient reviews what it describes, and {@see accept()} refuses
     * if the world moved in between.
     */
    public function materialValuesDigest(Envelope $envelope): string
    {
        return MaterialValues::forEnvelope($envelope);
    }

    // ---------------------------------------------------------------------------------
    // Locking, compare-and-swap, and the legality table
    // ---------------------------------------------------------------------------------

    /**
     * Upstream's per-set limits, the set's page limit, and the tenancy of every member: a
     * revision of another workspace's document is as absent here as anywhere else.
     *
     * The page limit (issue #298) refuses a change that adds pages and leaves the set over it.
     * A change that adds none (a reorder, a rename, a replacement, a removal) is never refused
     * for pages, so a draft admitted under a higher limit can still be cut down to fit.
     *
     * @throws DocumentSetChangeRejected
     */
    private function assertSetWithinLimits(Envelope $locked, DocumentSet $current, DocumentSet $next): void
    {
        if ($next->count() > DocumentSet::MAX_DOCUMENTS) {
            throw DocumentSetChangeRejected::tooMany(DocumentSet::MAX_DOCUMENTS);
        }

        $pages = $next->totalPages();

        if ($pages > DocumentSet::maxPages() && $pages > $current->totalPages()) {
            throw DocumentSetChangeRejected::tooManyPages($pages, DocumentSet::maxPages());
        }

        $revisions = DocumentRevision::query()
            ->with('document')
            ->whereIn('id', array_map(static fn (DocumentSetEntry $entry): int => $entry->revisionId, $next->entries))
            ->get()
            ->keyBy('id');

        $bytes = 0;

        foreach ($next->entries as $entry) {
            $revision = $revisions->get($entry->revisionId);

            if (! $revision instanceof DocumentRevision || $revision->document?->workspace_id !== $locked->workspace_id) {
                throw DocumentSetChangeRejected::notFound((string) ($entry->publicId ?? $entry->revisionId));
            }

            $bytes += (int) $revision->bytes;
        }

        if ($bytes > DocumentSet::MAX_TOTAL_BYTES) {
            throw DocumentSetChangeRejected::tooLarge($bytes, DocumentSet::MAX_TOTAL_BYTES);
        }
    }

    /**
     * The copied field schema with every field on its page's new absolute number, or nothing
     * when no field moves — so a rename or a replacement leaves the schema, and its digest,
     * byte-for-byte as they were.
     *
     * @return array<string, string>
     *
     * @throws DocumentSetChangeRejected
     */
    private function schemaFollowingPages(Envelope $locked, DocumentSetChange $change): array
    {
        $schema = $locked->fieldSchema();
        $fields = [];
        $stranded = [];
        $moved = false;

        foreach ($schema->fields as $field) {
            $page = $change->pageMap[$field->page] ?? null;

            if ($page === null) {
                $stranded[] = $field->id;

                continue;
            }

            $moved = $moved || $page !== $field->page;
            $fields[] = $page === $field->page ? $field : $field->onPage($page);
        }

        if ($stranded !== []) {
            throw DocumentSetChangeRejected::fieldsOnDocument((string) $change->documentId, $stranded);
        }

        if (! $moved) {
            return [];
        }

        $rewritten = $schema->withFields($fields);

        return [
            // Encoded here for the reason resolvedSchemaChanges() gives: a query-builder update
            // does not apply the model's casts.
            'field_schema' => json_encode($rewritten->toArray(), JSON_THROW_ON_ERROR),
            'field_schema_sha256' => hash('sha256', $rewritten->canonicalJson()),
        ];
    }

    /**
     * Run `$work` against a locked, version-checked copy of the envelope.
     *
     * `$expectedVersion` defaults to the version on the instance the caller handed in, which
     * makes optimistic concurrency the default rather than something a caller has to
     * remember: acting on a model you read before somebody else changed it is exactly the
     * race that must not succeed silently. A caller that genuinely wants "whatever is true
     * now" re-reads the row first, which is a visible decision.
     *
     * @template TResult
     *
     * @param  Closure(Envelope): TResult  $work
     * @return TResult
     */
    private function withLockedEnvelope(Envelope $envelope, ?int $expectedVersion, Closure $work): mixed
    {
        $expected = $expectedVersion ?? $envelope->version;

        return DB::transaction(function () use ($envelope, $expected, $work) {
            $locked = $this->lockEnvelope($envelope);

            if ($locked->version !== $expected) {
                throw StaleEnvelope::envelope($expected);
            }

            return $work($locked);
        });
    }

    /**
     * Refuse a page whose displayed review is no longer what the locked envelope holds.
     *
     * The material digest is compared first so that a change to the terms is reported as
     * one; a version that moved with the terms unchanged (another party's own values, a
     * correction) is still refused, because the acceptance would refuse it too and a save must
     * not hand the page a version it has not displayed.
     *
     * @throws StaleReview
     */
    private function assertReviewCurrent(Envelope $locked, ReviewedContent $reviewed): void
    {
        $material = MaterialValues::forEnvelope($locked);

        if ($material !== $reviewed->materialValuesSha256) {
            throw StaleReview::materialValuesMoved($reviewed->materialValuesSha256, $material);
        }

        if ($locked->version !== $reviewed->envelopeVersion) {
            throw StaleReview::envelopeVersionMoved($reviewed->envelopeVersion, $locked->version);
        }
    }

    private function lockEnvelope(Envelope $envelope): Envelope
    {
        $locked = Envelope::query()->whereKey($envelope->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            throw (new ModelNotFoundException)->setModel(Envelope::class, [$envelope->getKey()]);
        }

        return $locked;
    }

    /**
     * Always taken after the envelope lock.
     *
     * A fixed lock order is what stops two transitions on the same envelope from deadlocking
     * on MySQL and MariaDB when one starts from the envelope and the other from a recipient.
     */
    /**
     * Refuse a recipient's own move when the sender corrected their address after the request
     * loaded them.
     *
     * Every guest request loads its recipient before taking any lock. If `correct_contact`
     * commits in between, the request began under the old address's session, which the
     * correction ended; nothing it does may land on the newly addressed recipient. Comparing the
     * address the request loaded with the locked row's catches exactly that window. Acceptance
     * is held by the envelope version as well, which a correction bumps.
     */
    private function assertContactUnchanged(EnvelopeRecipient $locked, EnvelopeRecipient $loaded, string $action): void
    {
        if ($locked->email !== $loaded->email) {
            throw RecipientNotEligible::contactChanged($locked, $action);
        }
    }

    private function lockRecipient(EnvelopeRecipient $recipient): EnvelopeRecipient
    {
        $locked = EnvelopeRecipient::query()->whereKey($recipient->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            throw (new ModelNotFoundException)->setModel(EnvelopeRecipient::class, [$recipient->getKey()]);
        }

        return $locked;
    }

    /**
     * The compare-and-swap itself.
     *
     * One statement, guarded by the version the caller read. `$changes` carries scalars only
     * — this goes through the query builder, which does not run casts or model events — and
     * that is deliberate for a second reason too: a compare-and-swap has to be a single
     * `UPDATE`, so it cannot be an Eloquent save with observers in the middle.
     *
     * The version advances on every transition, including ones whose only effect is a
     * changed field value. That is what makes an earlier review detectably stale.
     *
     * @param  array<string, mixed>  $changes
     */
    private function commitEnvelope(Envelope $locked, array $changes): void
    {
        $expected = $locked->version;
        $changes['version'] = $expected + 1;
        $changes['updated_at'] = CarbonImmutable::now();

        $affected = Envelope::query()
            ->whereKey($locked->getKey())
            ->where('version', $expected)
            ->update($changes);

        if ($affected !== 1) {
            throw StaleEnvelope::envelope($expected);
        }

        $locked->refresh();
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function commitRecipient(EnvelopeRecipient $locked, array $changes): void
    {
        $expected = $locked->version;
        $changes['version'] = $expected + 1;
        $changes['updated_at'] = CarbonImmutable::now();

        $affected = EnvelopeRecipient::query()
            ->whereKey($locked->getKey())
            ->where('version', $expected)
            ->update($changes);

        if ($affected !== 1) {
            throw StaleEnvelope::recipient($expected);
        }

        $locked->refresh();
    }

    /**
     * Bring the caller's instance up to date with what was committed.
     *
     * Without this a caller would hold a model describing the state before its own
     * transition, and the next call on it would lose the compare-and-swap against a change
     * it made itself.
     */
    private function syncBack(Envelope|EnvelopeRecipient $caller, Envelope|EnvelopeRecipient $locked): void
    {
        $caller->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * @throws IllegalTransition
     */
    private function assertLegal(string $transition, Envelope $locked): EnvelopeState
    {
        if (! in_array($locked->state->value, self::TRANSITIONS[$transition], true)) {
            throw IllegalTransition::envelope($transition, $locked->state);
        }

        // A recipient cannot change an agreement once the deadline passes,
        // even before the hourly sweep records expiry. Use the locked row.
        if (in_array($transition, ['submit_values', 'decline', 'accept'], true)
            && $locked->expires_at !== null
            && $locked->expires_at->lessThanOrEqualTo(CarbonImmutable::now())) {
            throw IllegalTransition::envelopeExpired($locked->expires_at, $transition);
        }

        return $locked->state;
    }

    // ---------------------------------------------------------------------------------
    // Send-time gates
    // ---------------------------------------------------------------------------------

    /**
     * Turn every anchor in the copied field schema into a stored rectangle.
     *
     * Send is the authoritative resolution: the native API and the facade both build envelopes
     * straight from a document, with no publish step to have caught anything. Publishing a template
     * version resolves too, but that is an early warning while a sender can still fix it.
     *
     * An unplaceable anchor is collected rather than thrown, so it is reported in the same 422 as a
     * recipient with no email address instead of hiding the rest of the list. Nothing is placed at
     * a fallback position and nothing is quietly dropped. A document that cannot be read and a
     * resolver that contradicts itself are not the sender's to fix, and are not caught here.
     *
     * @param  list<array{code: string, message: string}>  $anchorProblems  Filled in on failure.
     */
    private function resolveAnchors(Envelope $envelope, array &$anchorProblems): AnchorResolutionOutcome
    {
        try {
            return $this->anchors->forEnvelope($envelope);
        } catch (AnchorResolutionFailed $failed) {
            $anchorProblems = $failed->toSendProblems();

            return AnchorResolutionOutcome::unchanged($envelope->fieldSchema());
        }
    }

    /**
     * The resolution to commit, confirmed against the row actually holding the lock.
     *
     * {@see send()} resolves before opening the transaction. The version check establishes that
     * the locked row is the one the caller read, but a caller may pass an `expectedVersion` that
     * does not match the instance it handed in, so the digest of the schema the pass ran against is
     * compared with the locked row's, and a disagreement resolves again inside the lock rather than
     * committing rectangles measured against a different field set.
     *
     * @param  list<array{code: string, message: string}>  $anchorProblems
     */
    private function resolutionFor(
        Envelope $locked,
        AnchorResolutionOutcome $prepared,
        array &$anchorProblems,
    ): AnchorResolutionOutcome {
        if (hash_equals((string) $locked->field_schema_sha256, $prepared->sourceSchemaSha256)) {
            return $prepared;
        }

        // The pre-computed pass — and any problems it found — describes another field set.
        $anchorProblems = [];

        return $this->resolveAnchors($locked, $anchorProblems);
    }

    /**
     * The columns that carry the resolved field set, or nothing at all when nothing moved.
     *
     * Written in the same statement as the transition to `sent`, so resolution and the invitations
     * it makes possible commit together: there is no window in which an envelope is sent with
     * unresolved anchors, and none in which it holds resolved rectangles for a send that rolled
     * back.
     *
     * @return array<string, mixed>
     */
    private function resolvedSchemaChanges(AnchorResolutionOutcome $resolution): array
    {
        if (! $resolution->changed()) {
            return [];
        }

        return [
            // Encoded here because a query-builder update does not apply the model's casts, and
            // this write has to be part of the compare-and-swap statement.
            'field_schema' => json_encode($resolution->schema->toArray(), JSON_THROW_ON_ERROR),
            'field_schema_sha256' => hash('sha256', $resolution->schema->canonicalJson()),
            'omitted_anchor_fields' => $resolution->omissions === []
                ? null
                : json_encode($resolution->omissionsToArray(), JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * Forget any value a sender supplied for a field that was then omitted.
     *
     * A sender may prefill an optional anchored field, and its anchor may then turn out not to be
     * in the document. The field is gone from the copied schema, but its `envelope_field_values`
     * row would outlive it — and the finalizer captures every row it finds, so the evidence would
     * describe a value for a field the agreement does not contain. Deleted in the same transaction
     * as the send.
     */
    private function discardOmittedValues(Envelope $locked, AnchorResolutionOutcome $resolution): void
    {
        if ($resolution->omissions === []) {
            return;
        }

        EnvelopeFieldValue::query()
            ->where('envelope_id', $locked->getKey())
            ->whereIn('schema_field_id', array_map(
                static fn (AnchorOmission $omission): string => $omission->fieldId,
                $resolution->omissions,
            ))
            ->delete();
    }

    /**
     * Everything that must be true before anyone is invited, reported all at once.
     *
     * The interesting rule is the last one. A required *material* field can only be
     * completed while content is still open, so a field whose owner will not get a turn
     * before the freeze can never be filled in: in parallel mode nobody can, because the
     * freeze happens at send, and in sequential mode nobody past the first stage can,
     * because the first acceptance freezes it. Sending such an envelope produces a deadlock
     * that only becomes visible once a person is sitting in front of an uncompletable form,
     * so it is refused here instead.
     *
     * `$schema` is the field set as it will be *stored*, which after anchor resolution is not
     * always the one on the row: a recipient whose only fields were omitted has nothing to do, and
     * that has to be caught here rather than by the person who opens the link.
     *
     * @param  list<array{code: string, message: string}>  $anchorProblems  Reported with the rest.
     *
     * @throws SendPreconditionsFailed
     */
    private function assertSendable(Envelope $locked, FieldSchemaDocument $schema, array $anchorProblems = []): void
    {
        $problems = $anchorProblems;
        $recipients = EnvelopeRecipient::query()
            ->where('envelope_id', $locked->getKey())
            ->get()
            ->keyBy('schema_recipient_id');

        if ($recipients->isEmpty()) {
            $problems[] = [
                'code' => 'no_recipients',
                'message' => 'The envelope has no recipients.',
            ];
        }

        foreach ($recipients as $recipient) {
            // A cc recipient owns no fields and gives no answer; all they are ever sent is the
            // completed copy, so an address to send it to is the one thing they need.
            if ($recipient->designation === RecipientDesignation::Cc) {
                if (! self::isDeliverableAddress($recipient->email)) {
                    $problems[] = [
                        'code' => 'recipient_missing_email',
                        'recipient' => $recipient->schema_recipient_id,
                        'message' => 'Recipient "'.$recipient->schema_recipient_id.'" is copied on the agreement '
                            .'and has no usable email address to send the completed copy to.',
                    ];
                }

                continue;
            }

            if (! self::isDeliverableAddress($recipient->email)) {
                $problems[] = [
                    'code' => 'recipient_missing_email',
                    'recipient' => $recipient->schema_recipient_id,
                    'message' => 'Recipient "'.$recipient->schema_recipient_id.'" has no usable email address.',
                ];
            }

            $required = array_filter(
                $schema->fieldsFor($recipient->schema_recipient_id),
                static fn (FieldDefinition $field): bool => $field->required,
            );

            if ($required === []) {
                $problems[] = [
                    'code' => 'recipient_has_no_required_field',
                    'recipient' => $recipient->schema_recipient_id,
                    'message' => 'Recipient "'.$recipient->schema_recipient_id.'" has no required field to complete, '
                        .'so there is nothing to ask them for.',
                ];
            }
        }

        $stored = $this->storedFieldIds($locked);

        foreach ($schema->fields as $field) {
            if (! $field->required || isset($stored[$field->id])) {
                continue;
            }

            // The service fills this in from the owner's attestation; nobody has to supply it.
            if (FieldMateriality::isServiceSupplied($field->type)) {
                continue;
            }

            if ($field->readOnly) {
                $problems[] = [
                    'code' => 'required_read_only_field_missing_value',
                    'field' => $field->id,
                    'recipient' => $field->recipientId,
                    'message' => 'Required field "'.$field->id.'" is read-only and has no value, so nobody can '
                        .'complete it.',
                ];

                continue;
            }

            if (! FieldMateriality::isMaterial($field->type)) {
                continue;
            }

            $owner = $recipients->get($field->recipientId);
            // A material field is only fillable by its owner if the owner is the *only*
            // person who acts before the content freezes. That is narrower than "stage one":
            // a sequential order may put several recipients in one stage, and the freeze
            // happens on the first acceptance, not at the end of the stage — so the second
            // member of stage one is already too late.
            $ownerActsAfterFreeze = $locked->signing_mode->freezesAtSend()
                || $owner === null
                || $owner->order_index > 1
                || count($schema->signingOrder[0] ?? []) > 1;

            if ($ownerActsAfterFreeze) {
                $problems[] = [
                    'code' => 'required_material_field_unfillable',
                    'field' => $field->id,
                    'recipient' => $field->recipientId,
                    'message' => 'Required field "'.$field->id.'" is part of the agreement\'s material content, '
                        .'but its recipient only acts after the content is frozen. Supply a value before sending.',
                ];
            }
        }

        // A draft saved before an upgrade recorded the previous notice. Nobody could sign it: the
        // page refuses an assent under a version it is not showing. Its notice is fixed at
        // creation, so the sender starts a new agreement.
        if ($locked->consent_policy_version !== ConsentPolicy::VERSION) {
            $problems[] = [
                'code' => 'consent_policy_outdated',
                'message' => 'This draft was saved under consent notice '.$locked->consent_policy_version
                    .', and this release shows '.ConsentPolicy::VERSION.'. Start a new agreement to send it.',
            ];
        }

        // docs/HANDOFF.md section 9: reject unusable or absent signing material before
        // inviting signers, and never downgrade the requested level.
        $unavailable = $this->assurance->unavailableReason($locked->assurance_level);

        if ($unavailable !== null) {
            $problems[] = [
                'code' => 'assurance_material_unavailable',
                'message' => $unavailable,
            ];
        }

        if ($problems !== []) {
            throw new SendPreconditionsFailed($problems);
        }
    }

    // ---------------------------------------------------------------------------------
    // Field values
    // ---------------------------------------------------------------------------------

    /**
     * @throws FieldSubmissionRejected
     */
    private function assertRecipientMaySubmit(
        Envelope $locked,
        EnvelopeRecipient $recipient,
        string $fieldId,
    ): FieldDefinition {
        $field = $locked->fieldSchema()->field($fieldId);

        if ($field === null) {
            throw FieldSubmissionRejected::unknownField($fieldId);
        }

        if ($field->recipientId !== $recipient->schema_recipient_id) {
            throw FieldSubmissionRejected::notOwned($fieldId, $field->recipientId);
        }

        if (FieldMateriality::isServiceSupplied($field->type)) {
            throw FieldSubmissionRejected::serviceSupplied($fieldId);
        }

        if ($field->readOnly) {
            throw FieldSubmissionRejected::readOnly($fieldId);
        }

        // Invariant 4. The recipient is `active`, so they have not signed; the only remaining
        // question is whether the field is theirs alone or part of the shared text.
        if ($locked->isContentFrozen() && FieldMateriality::isMaterial($field->type)) {
            throw FieldSubmissionRejected::frozen($fieldId);
        }

        return $field;
    }

    /**
     * @throws RequiredFieldsMissing
     */
    private function assertRequiredFieldsComplete(Envelope $locked, EnvelopeRecipient $recipient): void
    {
        $stored = $this->storedFieldIds($locked);
        $missing = [];

        foreach ($locked->fieldSchema()->fieldsFor($recipient->schema_recipient_id) as $field) {
            if (! $field->required || FieldMateriality::isServiceSupplied($field->type)) {
                continue;
            }

            if (! isset($stored[$field->id])) {
                $missing[] = $field->id;
            }
        }

        if ($missing !== []) {
            throw new RequiredFieldsMissing($recipient->schema_recipient_id, $missing);
        }
    }

    private function writeValue(
        Envelope $locked,
        FieldDefinition $field,
        mixed $value,
        ValueSource $source,
        ?int $recipientId,
    ): void {
        EnvelopeFieldValue::query()->updateOrCreate(
            [
                'envelope_id' => $locked->getKey(),
                'schema_field_id' => $field->id,
            ],
            [
                'recipient_id' => $recipientId,
                'value' => $value,
                'value_sha256' => CanonicalValue::digest($value),
                'set_by' => $source->value,
            ],
        );
    }

    /**
     * Remove a field's stored value. Whether there was one to remove.
     *
     * The row goes rather than being overwritten with `null`: the material digest and the
     * required-field check both treat an absent field as "not filled in", and a row holding
     * nothing would be a second spelling of that fact for every reader to get right.
     */
    private function removeValue(Envelope $locked, FieldDefinition $field): bool
    {
        return EnvelopeFieldValue::query()
            ->where('envelope_id', $locked->getKey())
            ->where('schema_field_id', $field->id)
            ->delete() > 0;
    }

    /**
     * Stamp every material value as frozen.
     *
     * Only rows that are not already frozen are touched, so an existing freeze time — which
     * evidence may already refer to — never moves.
     */
    private function stampMaterialValuesFrozen(Envelope $locked, CarbonImmutable $at): void
    {
        $materialFieldIds = FieldMateriality::materialFieldIds($locked->fieldSchema()->fields);

        if ($materialFieldIds === []) {
            return;
        }

        EnvelopeFieldValue::query()
            ->where('envelope_id', $locked->getKey())
            ->whereIn('schema_field_id', $materialFieldIds)
            ->whereNull('frozen_at')
            ->update(['frozen_at' => $at, 'updated_at' => $at]);
    }

    /**
     * The fields that hold a value somebody actually supplied.
     *
     * A row is not an answer. `false` is a legitimate stored value for a checkbox and an
     * empty string is a legitimate stored value for text, so counting rows made "required"
     * mean "the client sent this key once" — and a required tick box beside a term, which
     * {@see FieldMateriality} describes as *the term being accepted*, could be accepted
     * unticked by posting `{"values":{"buyer_ack": false}}` before signing
     * (docs/security/review-2026-09.md finding S-1).
     *
     * The rule is the client's, moved to where it is authoritative: `hasValue()` in
     * `resources/js/signing/fieldEntryReducer.ts` has always said a `false` and a blank
     * string are not supplied. It was the only place that said it.
     *
     * @return array<string, true>
     */
    private function storedFieldIds(Envelope $locked): array
    {
        $supplied = [];

        /** @var iterable<EnvelopeFieldValue> $rows */
        $rows = EnvelopeFieldValue::query()
            ->where('envelope_id', $locked->getKey())
            ->get(['schema_field_id', 'value']);

        foreach ($rows as $row) {
            if (self::countsAsSupplied($row->value)) {
                $supplied[(string) $row->schema_field_id] = true;
            }
        }

        return $supplied;
    }

    /**
     * Whether a stored value answers a required field.
     *
     * `null` is nothing. `false` is a refusal, not an answer. A string of whitespace is a
     * blank box that happens to contain spaces — `TrimStrings` catches that on an HTTP
     * request today, but the domain must not depend on an HTTP middleware for an invariant
     * a queue job or a console command can also reach. Everything else — a number, a
     * `true`, a data URL, an array — is a value.
     */
    private static function countsAsSupplied(mixed $value): bool
    {
        if ($value === null || $value === false) {
            return false;
        }

        return ! is_string($value) || trim($value) !== '';
    }

    /** The recipient a field belongs to, as a row rather than an id: the guards need its state. */
    private function ownerOf(Envelope $locked, FieldDefinition $field): ?EnvelopeRecipient
    {
        return EnvelopeRecipient::query()
            ->where('envelope_id', $locked->getKey())
            ->where('schema_recipient_id', $field->recipientId)
            ->first();
    }

    // ---------------------------------------------------------------------------------
    // Acceptance
    // ---------------------------------------------------------------------------------

    private function writeAttestation(
        Envelope $locked,
        EnvelopeRecipient $recipient,
        AcceptanceRequest $request,
        string $materialDigest,
        CarbonImmutable $acceptedAt,
    ): RecipientAttestation {
        $previous = RecipientAttestation::query()
            ->where('envelope_id', $locked->getKey())
            ->orderByDesc('id')
            ->first();

        $acceptedAtString = $acceptedAt->utc()->format(AttestationDigest::TIME_FORMAT);

        // v2: every input is exported in evidence.json or is a digest that is, so the digest
        // can be recomputed from an export alone. The previous row may be v1; `prev` is its
        // digest either way, so a chain that spans the change still links.
        $clientEvidenceSha256 = AttestationDigest::clientEvidenceSha256($request->clientEvidence);

        $digest = AttestationDigest::computeV2(
            $locked->public_id,
            $recipient->public_id,
            $locked->document_sha256,
            $locked->field_schema_sha256,
            $materialDigest,
            $locked->consent_policy_version,
            AttestationDigest::sessionRefSha256($request->sessionRef),
            $acceptedAtString,
            $request->verificationMethod,
            $clientEvidenceSha256,
            $previous?->attestation_sha256,
        );

        return RecipientAttestation::query()->create([
            'recipient_id' => $recipient->getKey(),
            'envelope_id' => $locked->getKey(),
            'document_sha256' => $locked->document_sha256,
            'field_schema_sha256' => $locked->field_schema_sha256,
            'material_values_sha256' => $materialDigest,
            'consent_policy_version' => $locked->consent_policy_version,
            'session_ref' => $request->sessionRef,
            'accepted_at' => $acceptedAt,
            'verification_method' => $request->verificationMethod,
            'otp_challenge_ref' => $request->otpChallengeRef,
            'client_evidence' => $request->clientEvidence,
            'client_evidence_sha256' => $clientEvidenceSha256,
            'prev_attestation_sha256' => $previous?->attestation_sha256,
            'attestation_sha256' => $digest,
            'encoding' => AttestationDigest::ENCODING_V2,
        ]);
    }

    /**
     * A repeat of an acceptance that already exists for this session.
     *
     * Returns the original attestation and publishes nothing, because nothing happened
     * (docs/ARCHITECTURE.md invariant 7). The envelope's current state is reported as both
     * `from` and `to` for the same reason.
     *
     * A repeat that quotes a *different* material digest is not a retry — it is a fresh
     * acceptance wearing a used session, and the honest answer is that the review is stale.
     */
    private function replayAcceptance(
        Envelope $locked,
        EnvelopeRecipient $recipient,
        RecipientAttestation $existing,
        AcceptanceRequest $request,
    ): AcceptanceResult {
        if ($existing->consent_policy_version !== $request->consentPolicyVersion) {
            throw new ConsentMismatch($request->consentPolicyVersion, $existing->consent_policy_version);
        }

        if ($existing->material_values_sha256 !== $request->reviewedMaterialSha256) {
            throw StaleReview::materialValuesMoved(
                $request->reviewedMaterialSha256,
                $existing->material_values_sha256,
            );
        }

        $recipient->refresh();

        return new AcceptanceResult(
            $locked,
            $recipient,
            $existing,
            true,
            $locked->state,
            $locked->state,
        );
    }

    // ---------------------------------------------------------------------------------
    // Ordering
    // ---------------------------------------------------------------------------------

    /**
     * Put every cc recipient of a draft outside the order: `copied`, stage 0.
     *
     * The factory has written them that way since issue #169's signing side, but a draft created
     * before it stored a cc recipient as `pending` in stage 1 — harmless while the send gate
     * refused such drafts, and an invitation to someone who must never be asked to act once it
     * stopped. Corrected here, under the envelope lock and before anything is released, so the
     * rule holds for every draft whatever order the code and its data were deployed in.
     */
    private function copyCcRecipients(Envelope $locked): void
    {
        EnvelopeRecipient::query()
            ->where('envelope_id', $locked->getKey())
            ->where('designation', RecipientDesignation::Cc->value)
            ->where('state', '!=', RecipientState::Copied->value)
            ->increment('version', 1, [
                'state' => RecipientState::Copied->value,
                'order_index' => 0,
                'updated_at' => CarbonImmutable::now(),
            ]);
    }

    /** Release one signing stage. Returns how many recipients it activated. */
    private function activateStage(Envelope $locked, int $stage, CarbonImmutable $at): int
    {
        return EnvelopeRecipient::query()
            ->where('envelope_id', $locked->getKey())
            ->where('order_index', $stage)
            ->where('state', RecipientState::Pending->value)
            ->increment('version', 1, ['state' => RecipientState::Active->value, 'updated_at' => $at]);
    }

    /** Release everyone at once. Parallel mode only, where there is one stage by construction. */
    private function activateAllPending(Envelope $locked, CarbonImmutable $at): int
    {
        return EnvelopeRecipient::query()
            ->where('envelope_id', $locked->getKey())
            ->where('state', RecipientState::Pending->value)
            ->increment('version', 1, ['state' => RecipientState::Active->value, 'updated_at' => $at]);
    }

    private function firstPendingStage(Envelope $locked): ?int
    {
        $stage = EnvelopeRecipient::query()
            ->where('envelope_id', $locked->getKey())
            ->where('state', RecipientState::Pending->value)
            ->min('order_index');

        return $stage === null ? null : (int) $stage;
    }

    /** Recipients who have neither signed nor declined. */
    private function outstandingRecipients(Envelope $locked): int
    {
        return EnvelopeRecipient::query()
            ->where('envelope_id', $locked->getKey())
            ->whereIn('state', [RecipientState::Pending->value, RecipientState::Active->value])
            ->count();
    }

    private function activeRecipients(Envelope $locked): int
    {
        return EnvelopeRecipient::query()
            ->where('envelope_id', $locked->getKey())
            ->where('state', RecipientState::Active->value)
            ->count();
    }

    /**
     * A stored reason: trimmed, optional, and bounded by the column.
     *
     * Over-long is refused rather than truncated. Silently cutting a cancellation reason in
     * half loses the half that said why.
     */
    private function reason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        $reason = trim($reason);

        if ($reason === '') {
            return null;
        }

        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException(
                'A reason may be at most '.self::MAX_REASON_LENGTH.' characters; '.mb_strlen($reason).' given.',
            );
        }

        return $reason;
    }

    /**
     * An address an invitation or completed copy can actually be sent to.
     *
     * Syntactically valid is not enough: a template's parties carry placeholder addresses on
     * the reserved `.invalid` top-level domain (RFC 2606) until a sender fills in the real
     * ones, and an erased recipient is tombstoned on it. Neither can ever be delivered, so
     * sending to one is refused at the gate rather than queued to bounce.
     */
    private static function isDeliverableAddress(?string $email): bool
    {
        if ($email === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        return ! str_ends_with(strtolower(rtrim($email, '.')), '.invalid');
    }
}

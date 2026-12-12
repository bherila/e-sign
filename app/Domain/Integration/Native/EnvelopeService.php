<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use App\Domain\Contracts\Lifecycle\ContractChangeRefused;
use App\Domain\Contracts\Lifecycle\EnvelopeContractLinks;
use App\Domain\Contracts\Lifecycle\EnvelopeLinkRequest;
use App\Domain\Contracts\Lifecycle\InvalidContractChange;
use App\Domain\Delivery\Events\Exceptions\InvitationResendRefused;
use App\Domain\Delivery\Events\InvitationResender;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Integration\SendRequests\SendRequests;
use App\Domain\Preparation\Documents\DocumentSet;
use App\Domain\Preparation\Documents\Models\Document;
use App\Domain\Preparation\Documents\Models\DocumentRevision;
use App\Domain\Preparation\Schema\RecipientDesignation;
use App\Domain\Preparation\Schema\SchemaVersion;
use App\Domain\Preparation\Templates\Models\Template;
use App\Domain\Preparation\Templates\Models\TemplateVersion;
use App\Domain\Signing\Capture\ConsentPolicy;
use App\Domain\Signing\Envelopes\DocumentSetChange;
use App\Domain\Signing\Envelopes\EnvelopeFactory;
use App\Domain\Signing\Envelopes\EnvelopeSourceSnapshot;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\EnvelopeStateMachine;
use App\Domain\Signing\Exceptions\DocumentSetChangeRejected;
use App\Domain\Signing\Exceptions\IllegalTransition;
use App\Domain\Signing\Exceptions\InvalidEnvelopeSnapshot;
use App\Domain\Signing\Exceptions\SendPreconditionsFailed;
use App\Domain\Signing\Exceptions\StaleEnvelope;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Everything an HTTP surface needs to do to an envelope, and nothing about HTTP.
 *
 * AGENTS.md: "One state machine. The Firma facade and the native API call the same domain
 * services." This class is where that promise is kept for the envelope family. It owns no
 * signing rules — every transition is a call into
 * {@see EnvelopeStateMachine}, and every creation goes through
 * {@see EnvelopeFactory} — and it owns exactly two things the state machine deliberately
 * does not:
 *
 * 1. **Turning an API request into a snapshot.** A template version or a document plus a
 *    field schema, with the caller's recipient contacts written into the copied schema
 *    before anything is persisted.
 * 2. **Tenancy.** Every lookup is constrained by the principal's workspace *before* the
 *    identifier from the URL is used, so another tenant's id is a 404 and not a 403
 *    (docs/HANDOFF.md section 10). There is no method here that takes an id without a
 *    workspace.
 *
 * A service credential is not a person, so envelopes it creates have `created_by = null`
 * rather than a fabricated user. The credential is recorded in the audit trail instead. The
 * sender's web pages call the same methods with the signed-in person, who is then the
 * envelope's creator and the audit actor.
 */
final readonly class EnvelopeService
{
    public function __construct(
        private EnvelopeFactory $factory,
        private EnvelopeStateMachine $machine,
        private AuditRecorder $audit,
        private EnvelopeContractLinks $links,
        private InvitationResender $resender,
        private SendRequests $sendRequests,
    ) {}

    /**
     * Create a draft from a published template version, or from a document plus a schema.
     *
     * The whole call is one transaction: an envelope whose prefills were rejected must not
     * survive as a half-built draft the client never learned about.
     *
     * @throws ApiException|InvalidEnvelopeSnapshot
     */
    public function create(
        Workspace $workspace,
        NewEnvelope $input,
        ?ServiceCredential $credential = null,
        ?User $creator = null,
    ): Envelope {
        // Parsed first, so a malformed `contract` is refused before anything is built.
        $link = $input->contract === null ? null : EnvelopeLinkRequest::fromInput($input->contract);

        $snapshot = $input->fromTemplate()
            ? $this->snapshotFromTemplate($workspace, $input)
            : $this->snapshotFromDocument($workspace, $input);

        return DB::transaction(function () use ($workspace, $snapshot, $input, $credential, $creator, $link): Envelope {
            $envelope = $this->factory->fromSnapshot($workspace, $snapshot, $creator);

            // Not a snapshot column, and deliberately so: the account of *how* somebody was
            // let in is recorded on their attestation, so tightening or relaxing this before
            // anyone has signed changes what will happen and not what did
            // (database/migrations/..._add_require_otp_to_workspaces_and_envelopes.php).
            if ($input->requireOtp !== null) {
                $envelope->require_otp = $input->requireOtp;
            }

            // The signer's buttons (issue #165). A template's values are copied now, so a
            // later template edit cannot change what this agreement offers; a value the
            // caller sent — null included — replaces the template's.
            $template = $input->fromTemplate()
                ? TemplateVersion::query()->where('public_id', $envelope->source_template_version_id)->first()?->template
                : null;

            $envelope->allow_decline = $input->allowDeclineSpecified ? $input->allowDecline : $template?->allow_decline;
            $envelope->show_save_for_later = $input->showSaveForLaterSpecified
                ? $input->showSaveForLater
                : $template?->show_save_for_later;

            if ($envelope->isDirty()) {
                $envelope->save();
            }

            if ($input->values !== []) {
                $this->machine->setSenderValues($envelope, $input->values);
            }

            // Sent against an existing contract: the Contracts module keeps the link, and attaches
            // the envelope there when it completes. Nothing about it is written to the envelope.
            if ($link !== null) {
                $this->links->link($envelope, $link, $this->actor($credential, $creator));
            }

            $this->audit->record(
                $this->actor($credential, $creator),
                'integration.native.envelope_created',
                $envelope,
                [
                    'envelope' => $envelope->public_id,
                    'source' => $input->fromTemplate() ? 'template_version' : 'document',
                    'source_template_version_id' => $envelope->source_template_version_id,
                    'require_otp' => $input->requireOtp,
                    'allow_decline' => $envelope->allow_decline,
                    'show_save_for_later' => $envelope->show_save_for_later,
                    'prefilled_fields' => array_keys($input->values),
                ],
            );

            return $this->reload($envelope);
        });
    }

    /**
     * The only supported way to reach an envelope from an API request.
     *
     * @throws ApiException 404 for an id in another workspace, exactly as for one that does
     *                      not exist.
     */
    public function find(Workspace $workspace, string $publicId): Envelope
    {
        $envelope = Envelope::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('public_id', $publicId)
            ->with('recipients')
            ->first();

        if (! $envelope instanceof Envelope) {
            throw ApiException::notFound('envelope');
        }

        return $envelope;
    }

    /**
     * Correct a draft: sender prefills, and the parties' contact details.
     *
     * Prefills go through {@see EnvelopeStateMachine::setSenderValues()}, which is what
     * decides whether a given field is the sender's to write — a read-only field is, a
     * signature never is, and a service-supplied one is nobody's.
     *
     * Contact corrections go through {@see EnvelopeStateMachine::correctRecipients()}, the
     * `update` transition: they rewrite `envelope_recipients.name` and `.email` and the
     * identity snapshot beside them, and they are allowed **only while the envelope is a
     * draft**. After send, an invitation has been addressed; the one correction offered then is
     * the agreement page's per-recipient one (EnvelopeStateMachine::correctRecipientContact(),
     * docs/delivery/mail.md), which this endpoint does not reach — so a non-draft envelope is refused with the same
     * `409 illegal_transition` any other illegal move gets. The early check below answers the
     * ordinary case; the authoritative one is made under the envelope lock, so a correction
     * racing a send cannot rewrite an address after the invitation was scheduled (S-5).
     *
     * The copied field schema is never touched. It is immutable by model guard
     * ({@see Envelope::SNAPSHOT_COLUMNS}) and by design: `schema_recipient_id` is the handle
     * a field uses to find its owner, and rewriting the schema would move fields.
     *
     * The contract the draft is sent against is set, replaced or cleared through the Contracts
     * module ({@see EnvelopeContractLinks}), also only while it is a draft.
     *
     * @param  array<string, mixed>  $values  Schema field id => value.
     * @param  list<array{id: string, name?: string|null, email?: string|null}>  $recipients
     * @param  array<string, mixed>|null  $contract  The `contract` object: `id` or `reference`, `kind`,
     *                                               `restates`, `effective_date`. Null clears it.
     * @param  bool  $contractSpecified  Whether the request said anything about the contract; when
     *                                   false, `$contract` is ignored and the link is left alone.
     * @param  string|null  $title  A new title; null leaves it alone. Drafts only, like the rest
     *                              ({@see EnvelopeStateMachine::retitle()}).
     *
     * @throws ApiException|IllegalTransition|ContractChangeRefused|InvalidContractChange
     */
    public function updateDraft(
        Envelope $envelope,
        array $values,
        array $recipients,
        ?ServiceCredential $credential = null,
        ?User $person = null,
        ?array $contract = null,
        bool $contractSpecified = false,
        ?string $title = null,
    ): Envelope {
        if ($envelope->state !== EnvelopeState::Draft) {
            throw IllegalTransition::envelope('update', $envelope->state);
        }

        $link = $contract === null ? null : EnvelopeLinkRequest::fromInput($contract);

        return DB::transaction(function () use ($envelope, $values, $recipients, $credential, $person, $link, $contractSpecified, $title): Envelope {
            $changed = $this->correctRecipients($envelope, $recipients);
            $retitled = $title !== null && $this->machine->retitle($envelope, $title);

            if ($values !== []) {
                $this->machine->setSenderValues($envelope, $values);
            }

            // `contract: null` clears a link; an object sets or replaces it; no key leaves it.
            if ($link !== null) {
                $this->links->link($envelope, $link, $this->actor($credential, $person));
            } elseif ($contractSpecified) {
                $this->links->unlink($envelope, $this->actor($credential, $person));
            }

            if ($changed !== [] || $values !== [] || $retitled) {
                $this->audit->record(
                    $this->actor($credential, $person),
                    'integration.native.envelope_updated',
                    $envelope,
                    [
                        'envelope' => $envelope->public_id,
                        'prefilled_fields' => array_keys($values),
                        'recipients_corrected' => $changed,
                    ] + ($retitled ? ['title' => $title] : []),
                );
            }

            // An agent's pending request to send this draft pins what it looked like; an edit
            // that changed it invalidates the request here, in the same transaction (issue #252).
            $this->sendRequests->reconcile($envelope, $this->actor($credential, $person));

            return $this->reload($envelope);
        });
    }

    /**
     * Change a draft's document set (issue #182), through the state machine, with an audit event.
     *
     * `$before` runs first inside the same transaction — the facade uses it to claim the upload a
     * change uses — so a change the state machine refuses leaves nothing claimed.
     *
     * @param  Closure(DocumentSet): DocumentSetChange  $change
     * @param  (Closure(): void)|null  $before
     *
     * @throws IllegalTransition|StaleEnvelope|DocumentSetChangeRejected
     */
    public function changeDocumentSet(
        Envelope $envelope,
        Closure $change,
        ?ServiceCredential $credential = null,
        ?Closure $before = null,
    ): Envelope {
        return DB::transaction(function () use ($envelope, $change, $credential, $before): Envelope {
            if ($before !== null) {
                $before();
            }

            $result = $this->machine->changeDocumentSet($envelope, $change);

            $this->audit->record(
                $this->actor($credential),
                'integration.envelope.document_set_changed',
                $envelope,
                [
                    'envelope' => $envelope->public_id,
                    'operation' => $result->operation,
                    'document_id' => $result->documentId,
                    'documents' => count($result->members),
                    'document_sha256' => $envelope->document_sha256,
                    'documents_version' => $envelope->documents_version,
                    'documents_layout_version' => $envelope->documents_layout_version,
                ],
            );

            $this->sendRequests->reconcile($envelope, $this->actor($credential));

            return $this->reload($envelope);
        });
    }

    /**
     * Send, through the state machine. From the native API — a credential, or a person whose
     * agent holds their OAuth token — the send is also audited with that caller as the actor,
     * as creation and correction are; the sender's pages and the facade keep their own trails.
     *
     * @throws SendPreconditionsFailed|IllegalTransition
     */
    public function send(Envelope $envelope, ?ServiceCredential $credential = null, ?User $person = null): Envelope
    {
        $this->machine->send($envelope);

        if ($credential !== null || $person !== null) {
            $this->audit->record($this->actor($credential, $person), 'integration.native.envelope_sent', $envelope, [
                'envelope' => $envelope->public_id,
            ]);
        }

        // Sent by someone allowed to: an agent's request to send it no longer stands.
        $this->sendRequests->reconcile($envelope, $this->actor($credential, $person));

        return $this->reload($envelope);
    }

    /**
     * Cancel, through the state machine; audited like {@see send()}.
     *
     * @throws IllegalTransition
     */
    public function cancel(Envelope $envelope, ?string $reason, ?ServiceCredential $credential = null, ?User $person = null, bool $onlyIfUnsigned = false): Envelope
    {
        $this->machine->cancel($envelope, $reason, onlyIfUnsigned: $onlyIfUnsigned);

        if ($credential !== null || $person !== null) {
            $this->audit->record($this->actor($credential, $person), 'integration.native.envelope_cancelled', $envelope, [
                'envelope' => $envelope->public_id,
                'reason' => $reason,
            ]);
        }

        $this->sendRequests->reconcile($envelope, $this->actor($credential, $person));

        return $this->reload($envelope);
    }

    /**
     * "Resend invitation" for one recipient, exactly as the sender's button and the facade's
     * resend do it ({@see InvitationResender}): a fresh signing link, the previous one revoked, a
     * new invitation message, and the same refusals — the agreement is not out for signature,
     * this recipient is not the one being waited on, or the cooldown since their last message has
     * not passed. Nothing in the signing state machine moves.
     *
     * The recipient is looked up inside the envelope, which was itself looked up inside the
     * workspace, so another envelope's recipient is a 404 like any other id.
     *
     * @throws ApiException|InvitationResendRefused
     */
    public function resendInvitation(Envelope $envelope, string $recipientPublicId, ?ServiceCredential $credential, ?User $person = null): Envelope
    {
        $recipient = $envelope->recipients()->where('public_id', $recipientPublicId)->first();

        if (! $recipient instanceof EnvelopeRecipient) {
            throw ApiException::notFound('recipient');
        }

        $this->resender->resend($recipient, $this->actor($credential, $person));

        return $this->reload($envelope);
    }

    /**
     * @return list<EnvelopeRecipient>
     */
    public function recipients(Envelope $envelope): array
    {
        return array_values($envelope->recipients()->get()->all());
    }

    /* ------------------------------------------------------------------ snapshots */

    /**
     * @throws ApiException|InvalidEnvelopeSnapshot
     */
    private function snapshotFromTemplate(Workspace $workspace, NewEnvelope $input): EnvelopeSourceSnapshot
    {
        // Constrained by workspace first: the subquery decides which versions exist for this
        // caller before the public id is compared, so another tenant's version is absent
        // rather than forbidden.
        $version = TemplateVersion::query()
            ->whereIn('template_id', Template::query()->inWorkspace($workspace)->select('id'))
            ->where('public_id', $input->templateVersionId)
            ->with(['template', 'documentRevision.document'])
            ->first();

        if (! $version instanceof TemplateVersion) {
            throw ApiException::notFound('template version');
        }

        $templateSnapshot = $version->snapshotForEnvelope();
        $templateSnapshot['field_schema'] = $this->withCopies(
            $this->withRecipientContacts($templateSnapshot['field_schema'], $input->recipients),
            $input->copies,
        );

        return EnvelopeSourceSnapshot::fromTemplateVersion($templateSnapshot, $this->overrides($input));
    }

    /**
     * @throws ApiException|InvalidEnvelopeSnapshot
     */
    private function snapshotFromDocument(Workspace $workspace, NewEnvelope $input): EnvelopeSourceSnapshot
    {
        $document = Document::query()
            ->inWorkspace($workspace)
            ->where('public_id', $input->documentId)
            ->first();

        if (! $document instanceof Document) {
            throw ApiException::notFound('document');
        }

        $revision = $document->reviewRevision();

        if ($revision === null) {
            throw ApiException::of(
                ErrorCode::TemplateState,
                'Document '.$document->public_id.' has no review revision yet, so there is nothing to send. '
                .'Upload has to finish preflight before an envelope can be built from it.',
            );
        }

        $schema = $this->withRecipientContacts($input->fieldSchema ?? [], $input->recipients);
        $additional = $this->additionalSetMembers($workspace, $input, $revision);

        return EnvelopeSourceSnapshot::fromArray(array_replace([
            'title' => $document->title,
            'document_revision_id' => $revision->getKey(),
            // A set's acceptances bind the set digest (docs/preparation/document-sets.md).
            'document_sha256' => $additional === [] ? $revision->sha256 : DocumentSet::of(array_map(
                static fn (DocumentRevision $member): array => [
                    'revision_id' => (int) $member->getKey(),
                    'title' => '',
                    'sha256' => $member->sha256,
                    'page_count' => max(1, (int) $member->page_count),
                ],
                [$revision, ...$additional],
            ))->digest(),
            'additional_document_revision_ids' => array_map(static fn (DocumentRevision $member): int => (int) $member->getKey(), $additional),
            'field_schema' => $schema,
            'consent_policy_version' => ConsentPolicy::VERSION,
        ], $this->overrides($input)));
    }

    /**
     * The decisions that belong to the envelope rather than to its source.
     *
     * `expires_in_hours` is spelled `expiration_hours` inside the Signing module; the
     * translation happens here, once, for the same reason
     * {@see EnvelopeSourceSnapshot::fromTemplateVersion()} translates the template's names.
     *
     * It is also the one property where "absent" and "null" differ: omitting the key takes
     * the default of seven days, and sending `null` means the envelope never expires. The
     * snapshot already draws that distinction, so the flag is carried this far rather than
     * being collapsed into a nullable int that cannot express both.
     *
     * @return array<string, mixed>
     */
    private function overrides(NewEnvelope $input): array
    {
        $overrides = [];

        foreach ([
            'title' => $input->title,
            'assurance_level' => $input->assuranceLevel,
            'signing_mode' => $input->signingMode,
        ] as $key => $value) {
            if ($value !== null) {
                $overrides[$key] = $value;
            }
        }

        if ($input->expirySpecified) {
            $overrides['expiration_hours'] = $input->expiresInHours;
        }

        return $overrides;
    }

    /**
     * Write the caller's contact details into the schema it is about to copy.
     *
     * The schema owns the recipient *ids*; the API supplies who is behind them for this
     * particular envelope. Doing it before the copy is what makes the envelope's recipients,
     * its identity snapshots, and the schema it was built from agree with each other from
     * the first row written.
     *
     * An id the schema does not declare is refused. Ignoring it would produce an envelope
     * addressed to somebody the caller never intended to leave out.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<array{id: string, name?: string|null, email?: string|null}>  $recipients
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    /**
     * The review revisions of a document set's members after the first (issue #163), in the
     * order the caller listed them. Each is held to what the first is: a document of this
     * workspace — another tenant's is absent, not forbidden — that has finished preflight.
     *
     * @return list<DocumentRevision>
     *
     * @throws ApiException
     */
    private function additionalSetMembers(Workspace $workspace, NewEnvelope $input, DocumentRevision $first): array
    {
        if (count($input->documentIds) < 2) {
            return [];
        }

        $members = [];

        foreach (array_slice($input->documentIds, 1) as $documentId) {
            $document = Document::query()->inWorkspace($workspace)->where('public_id', $documentId)->first();

            if (! $document instanceof Document) {
                throw ApiException::notFound('document');
            }

            $revision = $document->reviewRevision();

            if ($revision === null || $revision->page_count === null) {
                throw ApiException::of(
                    ErrorCode::TemplateState,
                    'Document '.$document->public_id.' has no review revision with a known page count yet, so it '
                    .'cannot join a document set. Upload has to finish preflight first.',
                );
            }

            $members[] = $revision;
        }

        if ($first->page_count === null) {
            throw ApiException::of(
                ErrorCode::TemplateState,
                'The first document has no known page count yet, so the set\'s pages cannot be numbered.',
            );
        }

        return $members;
    }

    /**
     * Add cc recipients to a template's parties (issue #169).
     *
     * A cc recipient owns no fields and sits outside `signing_order`, so adding one changes who
     * is sent the completed copy and nothing about what anybody signs. One whose address matches
     * (case-insensitively) a cc recipient the template already declares takes that recipient's
     * place rather than duplicating them, which is upstream's rule for the same request.
     *
     * Only schema 1.2 can say `designation`. A template written against 1.0 or 1.1 is lifted to
     * 1.2 for this envelope's copy when — and only when — a cc recipient is added: every later
     * version keeps every earlier one's meaning, the template's own document is untouched, and
     * an envelope with no added cc keeps the template's version, bytes and digest exactly.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<array{name: string|null, email: string|null}>  $copies
     * @return array<string, mixed>
     */
    private function withCopies(array $schema, array $copies): array
    {
        if ($copies === []) {
            return $schema;
        }

        $recipients = is_array($schema['recipients'] ?? null) ? array_values($schema['recipients']) : [];
        $ids = [];
        $copiedByEmail = [];

        foreach ($recipients as $index => $recipient) {
            $ids[(string) ($recipient['id'] ?? '')] = true;

            if (($recipient['designation'] ?? null) === RecipientDesignation::Cc->value && is_string($recipient['email'] ?? null)) {
                $copiedByEmail[mb_strtolower(trim($recipient['email']))] = $index;
            }
        }

        $next = 1;

        foreach ($copies as $copy) {
            $email = trim((string) ($copy['email'] ?? ''));
            $name = trim((string) ($copy['name'] ?? ''));
            $existing = $copiedByEmail[mb_strtolower($email)] ?? null;

            if ($existing !== null) {
                if ($name !== '') {
                    $recipients[$existing]['name'] = $name;
                }

                continue;
            }

            while (isset($ids['cc_'.$next])) {
                $next++;
            }

            $id = 'cc_'.$next;
            $ids[$id] = true;
            $copiedByEmail[mb_strtolower($email)] = count($recipients);
            $recipients[] = ['id' => $id, 'name' => $name, 'email' => $email, 'designation' => RecipientDesignation::Cc->value];
        }

        $schema['recipients'] = $recipients;

        if (version_compare((string) ($schema['schema_version'] ?? '1.0'), SchemaVersion::CURRENT, '<')) {
            $schema['schema_version'] = SchemaVersion::CURRENT;
        }

        return $schema;
    }

    private function withRecipientContacts(array $schema, array $recipients): array
    {
        if ($recipients === []) {
            return $schema;
        }

        $declared = [];

        foreach (is_array($schema['recipients'] ?? null) ? $schema['recipients'] : [] as $index => $recipient) {
            if (is_array($recipient) && isset($recipient['id']) && is_string($recipient['id'])) {
                $declared[$recipient['id']] = $index;
            }
        }

        $unknown = [];

        foreach ($recipients as $override) {
            $id = $override['id'];

            if (! isset($declared[$id])) {
                $unknown[] = $id;

                continue;
            }

            $index = $declared[$id];

            foreach (['name', 'email'] as $property) {
                $value = $override[$property] ?? null;

                if (is_string($value) && trim($value) !== '') {
                    $schema['recipients'][$index][$property] = trim($value);
                }
            }
        }

        if ($unknown !== []) {
            throw ApiException::of(
                ErrorCode::UnknownRecipient,
                'The field schema does not declare '.(count($unknown) === 1 ? 'a recipient' : 'recipients')
                .' with '.(count($unknown) === 1 ? 'id' : 'ids').' '.implode(', ', $unknown).'.',
                [
                    'unknown_recipient_ids' => $unknown,
                    'declared_recipient_ids' => array_keys($declared),
                ],
            );
        }

        return $schema;
    }

    /**
     * Rewrite the parties' contact details on a draft's recipient rows.
     *
     * @param  list<array{id: string, name?: string|null, email?: string|null}>  $recipients
     * @return list<string> The schema recipient ids that actually changed.
     *
     * @throws ApiException
     */
    private function correctRecipients(Envelope $envelope, array $recipients): array
    {
        if ($recipients === []) {
            return [];
        }

        // Schema recipient ids are part of the envelope's immutable snapshot, so checking them
        // before the lock is sound; the state check and the writes happen under it, in the
        // state machine (S-5).
        $rows = $envelope->recipients()->get()->keyBy('schema_recipient_id');
        $unknown = [];
        $corrections = [];

        foreach ($recipients as $override) {
            $row = $rows->get($override['id']);

            if (! $row instanceof EnvelopeRecipient) {
                $unknown[] = $override['id'];

                continue;
            }

            $corrections[$row->schema_recipient_id] = [
                'name' => isset($override['name']) && trim((string) $override['name']) !== ''
                    ? trim((string) $override['name'])
                    : $row->name,
                'email' => isset($override['email']) && trim((string) $override['email']) !== ''
                    ? trim((string) $override['email'])
                    : $row->email,
            ];
        }

        if ($unknown !== []) {
            throw ApiException::of(
                ErrorCode::UnknownRecipient,
                'This envelope has no recipient with '.(count($unknown) === 1 ? 'id' : 'ids').' '
                .implode(', ', $unknown).'.',
                [
                    'unknown_recipient_ids' => $unknown,
                    'declared_recipient_ids' => array_values($rows->keys()->all()),
                ],
            );
        }

        return $this->machine->correctRecipients($envelope, $corrections);
    }

    private function reload(Envelope $envelope): Envelope
    {
        return $envelope->refresh()->load('recipients');
    }

    private function actor(?ServiceCredential $credential, ?User $person = null): AuditActor
    {
        if ($person !== null) {
            return AuditActor::user($person);
        }

        return $credential === null
            ? AuditActor::system('integration.native')
            : AuditActor::system('integration.native credential '.$credential->prefix);
    }
}

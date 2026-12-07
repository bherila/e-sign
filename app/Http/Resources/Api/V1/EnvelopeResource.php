<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Contracts\Lifecycle\EnvelopeContractLinks;
use App\Domain\Delivery\Mail\RecipientDeliveryReader;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Integration\SendRequests\SendRequests;
use App\Domain\Preparation\Documents\DocumentSetEntry;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An envelope, as an integration polls it.
 *
 * `state` is the native lifecycle from docs/signing/state-machine.md, spelled exactly as the
 * enum spells it. It is a single string and not a set of booleans: the compatibility facade
 * owes the consumer's boolean status fields (docs/HANDOFF.md section 10) and translates for
 * them, and reproducing that shape here would put an unrelated vendor's ergonomics on our
 * own API forever.
 *
 * Two of these fields are load-bearing and easy to skim past:
 *
 * - **`version`** is the envelope's compare-and-swap token, not a document version. It moves
 *   on every transition, and a client that read an envelope, decided something, and wants to
 *   act on that decision safely can hand it back.
 * - **`content_frozen_at`** is the moment material content stopped being editable — the
 *   first acceptance, or send in parallel mode. After it, a prefill correction is refused
 *   rather than applied, so a caller can tell in advance which of its edits will be taken.
 *
 * `omitted_anchor_fields` is the third: normally empty, and when it is not it says that a field the
 * source declared was deliberately not placed, because its anchor declared that its text may
 * legitimately be absent and it was.
 *
 * The digests are published deliberately: `document_sha256` and `field_schema_sha256` are
 * what every attestation binds, so a caller can prove the envelope it is looking at is built
 * from the document and field set it thinks it is. No disk name and no storage path appear
 * here or anywhere else on this API.
 *
 * @mixin Envelope
 */
class EnvelopeResource extends JsonResource
{
    public static $wrap = null;

    /** The console viewer `send_request` is shown to, when it is a person and not an integration. */
    private ?User $viewer = null;

    private ?Workspace $viewerWorkspace = null;

    /**
     * Resolve for a person in the console: `send_request` then follows the same visibility as the
     * agreement page's request panel ({@see SendRequests::maySee()}), and is null for a member who
     * may not see the request.
     */
    public function forConsoleViewer(?Authenticatable $user, Workspace $workspace): static
    {
        $this->viewer = $user instanceof User ? $user : null;
        $this->viewerWorkspace = $workspace;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Envelope $envelope */
        $envelope = $this->resource;

        return [
            'id' => $envelope->public_id,
            'title' => $envelope->title,
            'state' => $envelope->state->value,
            'version' => $envelope->version,

            'signing_mode' => $envelope->signing_mode->value,
            'assurance_level' => $envelope->assurance_level->value,
            'consent_policy_version' => $envelope->consent_policy_version,

            'source_template_version_id' => $envelope->source_template_version_id,
            // For a document set, the set digest; see `documents` (docs/preparation/document-sets.md).
            'document_sha256' => $envelope->document_sha256,
            // The envelope's documents in order, each with the pages it occupies. One entry for a
            // single document, whose `id` is null: it has no set row (issue #163).
            'documents' => array_map(static fn (DocumentSetEntry $entry): array => [
                'id' => $entry->publicId,
                'position' => $entry->position,
                'title' => $entry->title,
                'sha256' => $entry->sha256,
                'first_page' => $entry->firstPage,
                'page_count' => $entry->pageCount,
            ], $envelope->documentSet()->entries),
            'field_schema_sha256' => $envelope->field_schema_sha256,

            'expires_in_hours' => $envelope->expiration_hours,
            'expires_at' => $envelope->expires_at?->toIso8601String(),
            'content_frozen_at' => $envelope->content_frozen_at?->toIso8601String(),

            'cancel_reason' => $envelope->cancel_reason,
            'finalization_failure_reason' => $envelope->finalization_failure_reason,

            // Empty for almost every envelope. Each entry names a field that was declared and
            // intentionally left out because its optional anchor was not in the document — the one
            // narrow compatibility option in docs/HANDOFF.md section 7 (docs/preparation/anchors.md).
            'omitted_anchor_fields' => $envelope->omittedAnchorFields(),

            // The existing contract this envelope was sent against, if any, and — once it has
            // completed — the instrument it became there (docs/contracts/README.md). Kept by the
            // Contracts module, never on the envelope; null for an envelope that starts a contract
            // of its own.
            'contract' => app(EnvelopeContractLinks::class)->describe($envelope),

            // Where a person reviews it in the console: the agreement's page, from which a draft
            // is edited and sent. A member's page, behind sign-in; the link grants nothing.
            'console_url' => route('agreements.show', [
                'workspace' => $envelope->relationLoaded('workspace')
                    ? $envelope->workspace?->public_id
                    : $envelope->workspace()->value('public_id'),
                'envelope' => $envelope->public_id,
            ]),

            // The latest request an agent made to send this envelope, and where it stands
            // (issue #252); null when no agent ever asked.
            'send_request' => $this->sendRequest($envelope, $request),

            'created_at' => $envelope->created_at?->toIso8601String(),
            'sent_at' => $envelope->sent_at?->toIso8601String(),
            'completed_at' => $envelope->completed_at?->toIso8601String(),
            'cancelled_at' => $envelope->cancelled_at?->toIso8601String(),
            'declined_at' => $envelope->declined_at?->toIso8601String(),
            'expired_at' => $envelope->expired_at?->toIso8601String(),

            'recipients' => $envelope->relationLoaded('recipients')
                ? $this->recipients($envelope, $request)
                : [],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sendRequest(Envelope $envelope, Request $request): ?array
    {
        $requests = app(SendRequests::class);
        $sendRequest = $requests->latestFor($envelope);

        if ($sendRequest === null) {
            return null;
        }

        if ($this->viewerWorkspace !== null
            && ($this->viewer === null || ! $requests->maySee($sendRequest, $this->viewer, $this->viewerWorkspace))) {
            return null;
        }

        return SendRequestResource::make($sendRequest)->resolve($request);
    }

    /**
     * The parties, each with what is known about the last signing message they were sent
     * (`delivery`, null until one is): did the invitation or reminder reach them, bounce, or get
     * reported as spam. A recipient is `active` either way, so the signing state cannot say.
     * Only here, on the one envelope; a list would read it once per row.
     *
     * @return list<array<string, mixed>>
     */
    private function recipients(Envelope $envelope, Request $request): array
    {
        $deliveries = app(RecipientDeliveryReader::class)->forEnvelope($envelope);

        return array_map(
            static fn (EnvelopeRecipient $recipient): array => RecipientResource::make($recipient)->resolve($request) + [
                'delivery' => ($deliveries[$recipient->public_id] ?? null)?->toArray(),
            ],
            array_values($envelope->recipients->all()),
        );
    }
}

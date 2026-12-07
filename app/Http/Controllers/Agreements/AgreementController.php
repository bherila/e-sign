<?php

declare(strict_types=1);

namespace App\Http\Controllers\Agreements;

use App\Domain\Delivery\Events\InvitationResender;
use App\Domain\Delivery\Events\RecipientContactCorrector;
use App\Domain\Delivery\Mail\RecipientDelivery;
use App\Domain\Delivery\Mail\RecipientDeliveryReader;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Finalization\EvidenceExporter;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Integration\Native\ArtifactLocator;
use App\Domain\Integration\Native\EnvelopeEventFeed;
use App\Domain\Integration\Native\EnvelopeService;
use App\Domain\Integration\Native\LocatedArtifact;
use App\Domain\Integration\SendRequests\SendRequest;
use App\Domain\Integration\SendRequests\SendRequests;
use App\Domain\Integration\SendRequests\SendRequestState;
use App\Domain\Preparation\Documents\DocumentSetEntry;
use App\Domain\Preparation\Documents\Models\DocumentRevision;
use App\Domain\Preparation\Schema\RecipientDesignation;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Envelopes\SignerButtons;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\OtpRequirement;
use App\Http\Controllers\Concerns\StreamsEnvelopeArtifacts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Agreements\AgreementRequest;
use App\Http\Requests\Agreements\ApproveSendRequestRequest;
use App\Http\Requests\Agreements\CancelAgreementRequest;
use App\Http\Requests\Agreements\CorrectRecipientContactRequest;
use App\Http\Requests\Agreements\DecideSendRequestRequest;
use App\Http\Requests\Agreements\ManageAgreementRequest;
use App\Http\Requests\Agreements\ReadAgreementAuditRequest;
use App\Http\Resources\Api\V1\EnvelopeResource;
use App\Http\Resources\Api\V1\EventResource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One agreement, for the people in its workspace: who it is with and where each of them is,
 * its documents, its timeline, and — once it has completed — the sealed PDF and the evidence.
 *
 * Every action is a call into the same {@see EnvelopeService} the native API uses, so a send
 * or a cancel here is the same transition, with the same refusals, as one made by an
 * integration. What this adds is the person: each action is audited against the signed-in
 * user who took it.
 *
 * Who may do what:
 *
 * | Action | Permission |
 * |---|---|
 * | read the agreement, download its documents and sealed PDF | `view` |
 * | read the timeline, download the evidence bundle | `readAudit` |
 * | send, cancel | `createEnvelopes` |
 * | see an agent's send request, decline it | the person the agent acts for, owners, administrators |
 * | approve it (sending as the approver) | the same, with `createEnvelopes` |
 */
class AgreementController extends Controller
{
    use RespondsWithDomainErrors;
    use StreamsEnvelopeArtifacts;

    public function __construct(
        private readonly EnvelopeService $envelopes,
        private readonly EnvelopeEventFeed $events,
        private readonly ArtifactLocator $artifacts,
        private readonly EvidenceExporter $exporter,
        private readonly AuditRecorder $audit,
        private readonly OtpRequirement $otp,
        private readonly SignerButtons $buttons,
        private readonly RecipientDeliveryReader $deliveries,
        private readonly InvitationResender $resender,
        private readonly RecipientContactCorrector $corrector,
        private readonly SendRequests $sendRequests,
    ) {}

    public function show(AgreementRequest $request): View|JsonResponse
    {
        $payload = $this->payload($request);

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return view('agreements.show', [
            'title' => $request->envelope()->title,
            'payload' => $payload,
        ]);
    }

    public function events(ReadAgreementAuditRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $page = $this->events->forEnvelope(
                $request->workspace(),
                $request->envelope(),
                $request->cursor(),
                $request->limit(),
            );

            return response()->json($page->toResponse(
                static fn (mixed $event): array => EventResource::make($event)->resolve($request),
            ));
        });
    }

    public function send(ManageAgreementRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $envelope = $this->envelopes->send($request->envelope());

            $this->audit->record(AuditActor::user($request->currentUser()), 'agreements.envelope_sent', $envelope, [
                'envelope' => $envelope->public_id,
            ]);

            return response()->json($this->payload($request, $envelope));
        });
    }

    /**
     * Approve an agent's send request (issue #252): the draft is sent as the signed-in person,
     * exactly as it stood when the agent asked and as the page showed it (`digest`).
     */
    public function approveSendRequest(ApproveSendRequestRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $envelope = $this->sendRequests->approve($request->sendRequest(), $request->currentUser(), $request->digest());

            return response()->json($this->payload($request, $envelope->load('recipients')));
        });
    }

    /** Decline an agent's send request, with an optional reason the agent can read. */
    public function declineSendRequest(DecideSendRequestRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $this->sendRequests->decline($request->sendRequest(), $request->currentUser(), $request->reason());

            return response()->json($this->payload($request, $request->envelope()->refresh()->load('recipients')));
        });
    }

    public function cancel(CancelAgreementRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $envelope = $this->envelopes->cancel($request->envelope(), $request->reason());

            $this->audit->record(AuditActor::user($request->currentUser()), 'agreements.envelope_cancelled', $envelope, [
                'envelope' => $envelope->public_id,
                'reason' => $request->reason(),
            ]);

            return response()->json($this->payload($request, $envelope));
        });
    }

    /**
     * "Resend invitation" for one recipient: a fresh link, the old one revoked, a new message.
     * InvitationResender decides whether it may happen; a refusal is the service's own sentence.
     */
    public function resendInvitation(ManageAgreementRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $envelope = $request->envelope();

            /** @var EnvelopeRecipient $recipient */
            $recipient = $envelope->recipients()
                ->where('public_id', (string) $request->route('recipient'))
                ->firstOrFail();

            $this->resender->resend($recipient, AuditActor::user($request->currentUser()));

            return response()->json($this->payload($request, $envelope->refresh()));
        });
    }

    public function correctContact(CorrectRecipientContactRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $envelope = $request->envelope();

            /** @var EnvelopeRecipient $recipient */
            $recipient = $envelope->recipients()
                ->where('public_id', (string) $request->route('recipient'))
                ->firstOrFail();

            $result = $this->corrector->correct(
                $recipient,
                $request->contactName(),
                $request->contactEmail(),
                AuditActor::user($request->currentUser()),
            );

            return response()->json([
                ...$this->payload($request, $envelope->refresh()->load('recipients')),
                'correction' => [
                    'changed' => $result['changed'],
                    'reinvited' => $result['invitation'] !== null,
                ],
            ]);
        });
    }

    public function download(AgreementRequest $request): StreamedResponse|JsonResponse
    {
        $envelope = $request->envelope();
        $artifact = (string) $request->route('artifact');

        // The machine evidence document is part of the audit trail, like the bundle it ships in:
        // a role that may read the agreement but not its audit trail gets the signed PDF only.
        $located = $this->artifacts->find($envelope, $artifact);

        if ($located instanceof LocatedArtifact
            && $located->kind === ArtifactKind::EvidenceJson->value
            && ! $request->can(WorkspacePermission::ReadAudit)) {
            abort(403);
        }

        try {
            return $this->streamArtifact($envelope, $artifact);
        } catch (\Throwable $exception) {
            return $this->answering(static fn () => throw $exception);
        }
    }

    public function bundle(ReadAgreementAuditRequest $request): StreamedResponse|JsonResponse
    {
        $envelope = $request->envelope();

        try {
            return $this->streamEvidenceBundle($envelope);
        } catch (\Throwable $exception) {
            return $this->answering(static fn () => throw $exception);
        }
    }

    protected function artifactLocator(): ArtifactLocator
    {
        return $this->artifacts;
    }

    protected function evidenceExporter(): EvidenceExporter
    {
        return $this->exporter;
    }

    /**
     * Everything the page shows, in one answer, so a send or a cancel can hand back the page's
     * new state rather than leave it to re-fetch.
     *
     * @return array<string, mixed>
     */
    private function payload(AgreementRequest $request, ?Envelope $envelope = null): array
    {
        $envelope ??= $request->envelope();
        $envelope->loadMissing('recipients');
        $workspace = $request->workspace();
        $ids = ['workspace' => $workspace->public_id, 'envelope' => $envelope->public_id];

        $canManage = $request->can(WorkspacePermission::CreateEnvelopes);
        $canReadAudit = $request->can(WorkspacePermission::ReadAudit);
        $completed = $envelope->state === EnvelopeState::Completed;
        $sendRequest = $this->sendRequestPanel($request, $envelope, $ids);

        return [
            'workspace' => ['publicId' => $workspace->public_id, 'name' => $workspace->name],
            'envelope' => EnvelopeResource::make($envelope)->forConsoleViewer($request->currentUser(), $workspace)->resolve($request),
            'settings' => [
                'signingMode' => $envelope->signing_mode->value,
                'expiresAt' => $envelope->expires_at?->toIso8601String(),
                'expiresInHours' => $envelope->expiration_hours,
                'requireOtp' => $this->otp->for($envelope),
                'allowDecline' => $this->buttons->allowDecline($envelope),
                'showSaveForLater' => $this->buttons->showSaveForLater($envelope),
                'fromTemplate' => $envelope->source_template_version_id !== null,
            ],
            'documents' => $this->documents($envelope, $workspace->public_id),
            'deliveries' => $this->deliveries($envelope, $ids, $canManage),
            'contactCorrections' => $canManage ? $this->contactCorrections($envelope, $ids) : [],
            'artifacts' => $completed ? $this->artifactRows($envelope, $ids, $canReadAudit) : [],
            'sendRequest' => $sendRequest,
            'permissions' => [
                'manage' => $canManage,
                'readAudit' => $canReadAudit,
            ],
            'actions' => [
                // While an agent's request waits for this person, they send by approving it, which
                // settles the request; the plain send button would leave it to be invalidated.
                'send' => $canManage && $envelope->state === EnvelopeState::Draft && ! ($sendRequest['canApprove'] ?? false),
                'cancel' => $canManage && in_array($envelope->state, [EnvelopeState::Draft, EnvelopeState::Sent, EnvelopeState::InProgress], true),
                'edit' => $canManage && $envelope->state === EnvelopeState::Draft && Route::has('agreements.edit'),
            ],
            'urls' => [
                'list' => route('agreements.index', ['workspace' => $workspace->public_id]),
                'self' => route('agreements.show', $ids),
                'send' => route('agreements.send', $ids),
                'cancel' => route('agreements.cancel', $ids),
                'events' => $canReadAudit ? route('agreements.events', $ids) : null,
                'evidenceBundle' => $canReadAudit && $completed ? route('agreements.evidence-bundle', $ids) : null,
                'edit' => Route::has('agreements.edit') ? route('agreements.edit', $ids) : null,
            ],
        ];
    }

    /**
     * The latest agent send request on this agreement, for a person who may see it (issue #252):
     * who asked and when, where it stands, and — while it is pending — the digest of exactly what
     * approving it sends: the documents with a link to each, the recipients in order with their
     * roles and the fields each fills (with any value already filled in), and the invitation's
     * subject and message. `digest.sha256` is what Approve sends back.
     *
     * @param  array{workspace: string, envelope: string}  $ids
     * @return array<string, mixed>|null
     */
    private function sendRequestPanel(AgreementRequest $request, Envelope $envelope, array $ids): ?array
    {
        $sendRequest = $this->sendRequests->latestFor($envelope);
        $user = $request->currentUser();
        $workspace = $request->workspace();

        if (! $sendRequest instanceof SendRequest || ! $this->sendRequests->maySee($sendRequest, $user, $workspace)) {
            return null;
        }

        $status = $this->sendRequests->status($sendRequest, $envelope);
        $pending = $status['state'] === SendRequestState::Pending;
        $digest = null;

        if ($pending) {
            $digest = $this->sendRequests->digest($envelope);
            $views = [];

            foreach ($this->documents($envelope, $workspace->public_id) as $document) {
                $views[$document['position']] = $document['viewUrl'];
            }

            $digest['documents'] = array_map(static fn (array $document): array => [
                'position' => $document['position'],
                'title' => $document['title'],
                'pageCount' => $document['page_count'],
                'viewUrl' => $views[$document['position']] ?? null,
            ], $digest['documents']);
        }

        $routeIds = [...$ids, 'sendRequest' => $sendRequest->public_id];

        return [
            'id' => $sendRequest->public_id,
            'state' => $status['state']->value,
            'requestedBy' => $sendRequest->requesterLabel(),
            'requestedVia' => $sendRequest->requested_via,
            'requestedAt' => $sendRequest->requested_at->toIso8601String(),
            'expiresAt' => $sendRequest->expires_at->toIso8601String(),
            'settledAt' => $sendRequest->settled_at?->toIso8601String(),
            'settledBy' => $sendRequest->settledBy?->name,
            'declineReason' => $sendRequest->decline_reason,
            'invalidatedReason' => $status['invalidated_reason'],
            'canApprove' => $pending && $this->sendRequests->mayApprove($sendRequest, $user, $workspace),
            'canDecline' => $pending,
            'digest' => $digest,
            'urls' => [
                'approve' => route('agreements.send-requests.approve', $routeIds),
                'decline' => route('agreements.send-requests.decline', $routeIds),
            ],
        ];
    }

    /**
     * What happened to the last signing message each recipient was sent, keyed by recipient id,
     * with the resend link where a resend is possible. A recipient never sent one is absent.
     *
     * @param  array{workspace: string, envelope: string}  $ids
     * @return array<string, array<string, mixed>>
     */
    private function deliveries(Envelope $envelope, array $ids, bool $canManage): array
    {
        $deliveries = $this->deliveries->forEnvelope($envelope);
        $rows = [];

        foreach ($envelope->recipients as $recipient) {
            $delivery = $deliveries[$recipient->public_id] ?? null;
            $resendable = $canManage && $this->resender->isResendable($recipient);

            if ($delivery === null && ! $resendable) {
                continue;
            }

            $rows[$recipient->public_id] = [
                ...($delivery?->toArray() ?? ['kind' => null, 'state' => null, 'at' => null, 'bounce' => null, 'needs_attention' => false]),
                'needs_attention' => $delivery instanceof RecipientDelivery && $delivery->needsAttention,
                'resend_url' => $resendable
                    ? route('agreements.recipients.resend-invitation', [...$ids, 'recipient' => $recipient->public_id])
                    : null,
            ];
        }

        return $rows;
    }

    /**
     * Where to correct each recipient's name or address, keyed by recipient id, for the ones a
     * correction after send can still reach: the agreement is out, and they are a signer or an
     * approver who has not acted. Whether they have already filled in fields is the server's to
     * answer when asked (ContactCorrectionRefused); it is not worth a query per recipient here.
     *
     * @param  array{workspace: string, envelope: string}  $ids
     * @return array<string, string>
     */
    private function contactCorrections(Envelope $envelope, array $ids): array
    {
        if (! in_array($envelope->state, [EnvelopeState::Sent, EnvelopeState::InProgress], true)) {
            return [];
        }

        $urls = [];

        foreach ($envelope->recipients as $recipient) {
            if ($recipient->designation === RecipientDesignation::Cc
                || ! in_array($recipient->state, [RecipientState::Pending, RecipientState::Active], true)) {
                continue;
            }

            $urls[$recipient->public_id] = route('agreements.recipients.correct-contact', [...$ids, 'recipient' => $recipient->public_id]);
        }

        return $urls;
    }

    /**
     * The documents the parties review, in order, each with an inline view of the exact
     * revision the agreement binds.
     *
     * @return list<array{position: int, title: string, pageCount: int, viewUrl: string|null}>
     */
    private function documents(Envelope $envelope, string $workspaceId): array
    {
        $entries = $envelope->documentSet()->entries;
        $revisions = DocumentRevision::query()
            ->whereIn('id', array_map(static fn (DocumentSetEntry $entry): int => $entry->revisionId, $entries))
            ->with('document')
            ->get()
            ->keyBy('id');

        return array_map(static function (DocumentSetEntry $entry) use ($revisions, $workspaceId): array {
            $revision = $revisions->get($entry->revisionId);
            $document = $revision instanceof DocumentRevision ? $revision->document : null;

            return [
                'position' => $entry->position,
                'title' => $entry->title,
                'pageCount' => $entry->pageCount,
                'viewUrl' => $document !== null && $revision instanceof DocumentRevision
                    ? route('documents.revisions.view', [
                        'workspace' => $workspaceId,
                        'document' => $document->public_id,
                        'revision' => $revision->public_id,
                    ])
                    : null,
            ];
        }, $entries);
    }

    /**
     * @param  array{workspace: string, envelope: string}  $ids
     * @return list<array<string, mixed>>
     */
    private function artifactRows(Envelope $envelope, array $ids, bool $canReadAudit): array
    {
        $visible = array_values(array_filter(
            $this->artifacts->forEnvelope($envelope),
            static fn (LocatedArtifact $artifact): bool => $canReadAudit || $artifact->kind !== ArtifactKind::EvidenceJson->value,
        ));

        return array_map(static fn (LocatedArtifact $artifact): array => [
            'id' => $artifact->id,
            'kind' => $artifact->kind,
            'documentPosition' => $artifact->documentPosition,
            'filename' => $artifact->filename,
            'bytes' => $artifact->bytes,
            'sha256' => $artifact->sha256,
            'download' => route('agreements.artifacts.download', $ids + ['artifact' => $artifact->id]),
        ], $visible);
    }
}

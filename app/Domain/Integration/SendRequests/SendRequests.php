<?php

declare(strict_types=1);

namespace App\Domain\Integration\SendRequests;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Integration\Native\ApiException;
use App\Domain\Integration\Native\ErrorCode;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\EnvelopeStateMachine;
use App\Domain\Signing\Exceptions\IllegalTransition;
use App\Domain\Signing\Exceptions\SendPreconditionsFailed;
use App\Domain\Signing\Exceptions\StaleEnvelope;
use App\Domain\Signing\Models\Envelope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Agent send requests (issue #252): an agent that may not send asks to, and a person approves or
 * declines in the app. Docs: docs/operations/workspace-settings.md, "Send requests".
 *
 * ## Who
 *
 * Any API caller holding `envelopes:write` whose send is not allowed asks instead of sending: a
 * person's agent whose agent permissions do not let it send, and a service credential calling
 * send_envelope over MCP while its "may send" flag is off ({@see SendRequester::forSend()}). The
 * person the agent acts for, and the workspace's owners and administrators, see the request and
 * may decline it ({@see maySee()}); those of them who may send envelopes in the workspace may
 * approve it ({@see mayApprove()}), and the envelope is then sent as the approver.
 *
 * ## One pending request per draft, settled once
 *
 * A draft has at most one pending request (a unique index on `pending_envelope_id`); asking again
 * while one is pending returns it. Every settlement — approve, decline, expire, invalidate — locks
 * the envelope's row, then the request's, re-reads the request, and moves `state` from `pending`
 * with a compare-and-swap ({@see settle()}), so exactly one of them wins even on SQLite, where
 * `lockForUpdate()` is a no-op. The order (envelope, then request) is the order a draft edit takes
 * them in too, so the two never wait on each other the other way round.
 *
 * ## What is approved is what was asked
 *
 * A request pins the digest of the draft ({@see SendRequestContent}). An edit made through the
 * envelope service invalidates the request in the same transaction ({@see reconcile()}). Approving
 * re-computes the digest under the envelope lock and refuses unless it equals both the pinned one
 * and the one the approver's page was rendered from; then it sends through the state machine with
 * the version it just read, so an edit that slipped in after the check loses the state machine's
 * compare-and-swap and nothing is sent.
 *
 * ## Expiry
 *
 * A request lapses `esign.agents.send_request_ttl_hours` after it was made (seven days by default).
 * Reads compute it: a pending request past its time, or whose draft has changed, reads as
 * `expired` or `invalidated` at once ({@see status()}) without writing anything, as GET never
 * does. The state is written, and audited, by the next action on the request or the draft, and by
 * `esign:agents:settle-send-requests`, which the scheduler runs hourly ({@see sweep()}).
 */
final readonly class SendRequests
{
    public const ACTION_REQUESTED = 'agents.send_request_created';

    public const ACTION_APPROVED = 'agents.send_request_approved';

    public const ACTION_DECLINED = 'agents.send_request_declined';

    public const ACTION_EXPIRED = 'agents.send_request_expired';

    public const ACTION_INVALIDATED = 'agents.send_request_invalidated';

    /** Default lifetime of a request, in hours, when the configuration says nothing usable. */
    public const DEFAULT_TTL_HOURS = 168;

    public function __construct(
        private SendRequestContent $content,
        private EnvelopeStateMachine $machine,
        private AuditRecorder $audit,
        private SendRequestNotifier $notifier,
        private Repository $config,
    ) {}

    /**
     * Ask to send a draft: record a request, or return the one already pending for it.
     *
     * @throws IllegalTransition When the envelope is not a draft, exactly as sending it would be.
     */
    public function request(Envelope $envelope, SendRequester $requester): SendRequest
    {
        // A request that has lapsed or no longer describes the draft is settled first, so asking
        // again opens a fresh one rather than handing back one nobody can approve.
        $this->reconcile($envelope);

        try {
            return DB::transaction(fn (): SendRequest => $this->open($envelope, $requester));
        } catch (UniqueConstraintViolationException) {
            // Another call opened one between our look and our insert: that one is the request.
            return $this->pendingFor($envelope) ?? throw IllegalTransition::envelope('send', EnvelopeState::Draft);
        }
    }

    /**
     * Approve: send the draft as `$approver`, through the ordinary send.
     *
     * `$digest` is the digest the approver's page was rendered from. A draft that differs from it
     * is refused as stale; one that differs from what the agent asked for also invalidates the
     * request. Every refusal is `409 conflict` with `details.reason` (`stale_digest` or
     * `not_pending`) and `details.state`, the request's state afterwards.
     *
     * @throws ApiException|SendPreconditionsFailed|IllegalTransition
     */
    public function approve(SendRequest $request, User $approver, string $digest): Envelope
    {
        try {
            $outcome = DB::transaction(function () use ($request, $approver, $digest): Envelope|ApiException {
                [$envelope, $locked] = $this->lock($request);
                // The draft as it is now, against the page the approver was shown.
                $staleView = $envelope->state === EnvelopeState::Draft
                    && ! hash_equals($this->content->sha256($envelope), $digest);
                $refusal = $this->settleIfSpent($locked, $envelope, AuditActor::user($approver));

                if ($refusal !== null) {
                    // Already settled, or settled now as expired or invalidated: committed, then
                    // refused. A page that no longer matches the draft is told so first.
                    return $staleView ? self::stale($locked->refresh()) : $refusal;
                }

                // Still pending and still what the agent asked for, but not what this page showed.
                if ($staleView) {
                    return self::stale($locked);
                }

                $this->settle($locked, SendRequestState::Approved, ['settled_by_user_id' => $approver->getKey()]);

                // The version just read under the lock: anything that moved the draft since loses
                // the state machine's compare-and-swap, and the whole approval rolls back.
                $this->machine->send($envelope, $envelope->version);

                $this->audit->record(AuditActor::user($approver), self::ACTION_APPROVED, $envelope, [
                    ...$this->describe($locked, $envelope),
                    'content_sha256' => $locked->content_sha256,
                ]);
                $this->audit->record(AuditActor::user($approver), 'agreements.envelope_sent', $envelope, [
                    'envelope' => $envelope->public_id,
                    'send_request' => $locked->public_id,
                ]);

                return $envelope->refresh();
            });
        } catch (StaleEnvelope) {
            // The draft moved between the check and the send. Nothing was sent; settle what the
            // move did to the request, and say the page is out of date.
            $this->reconcile($request->envelope()->firstOrFail());

            throw self::stale($request->refresh());
        }

        if ($outcome instanceof ApiException) {
            throw $outcome;
        }

        return $outcome;
    }

    /**
     * Decline, with an optional reason the agent can read.
     *
     * @throws ApiException `409 conflict`, `details.reason` `not_pending`, for a request already settled.
     */
    public function decline(SendRequest $request, User $person, ?string $reason): SendRequest
    {
        $reason = $reason === null || trim($reason) === '' ? null : mb_substr(trim($reason), 0, SendRequest::MAX_DECLINE_REASON_LENGTH);

        $outcome = DB::transaction(function () use ($request, $person, $reason): SendRequest|ApiException {
            [$envelope, $locked] = $this->lock($request);
            $refusal = $this->settleIfSpent($locked, $envelope, AuditActor::user($person));

            if ($refusal !== null) {
                return $refusal;
            }

            $this->settle($locked, SendRequestState::Declined, [
                'settled_by_user_id' => $person->getKey(),
                'decline_reason' => $reason,
            ]);

            $this->audit->record(AuditActor::user($person), self::ACTION_DECLINED, $envelope, [
                ...$this->describe($locked, $envelope),
                'reason' => $reason,
            ]);

            return $locked->refresh();
        });

        if ($outcome instanceof ApiException) {
            throw $outcome;
        }

        return $outcome;
    }

    /**
     * Settle the envelope's pending request if it is spent: past its time (`expired`), or no longer
     * describing the draft, because the draft changed or left `draft` (`invalidated`). Called by
     * every path that changes a draft, inside its transaction, with the person or caller who made
     * the change as `$actor`.
     */
    public function reconcile(Envelope $envelope, ?AuditActor $actor = null): void
    {
        $pending = $this->pendingFor($envelope);

        if ($pending === null) {
            return;
        }

        DB::transaction(function () use ($pending, $actor): void {
            [$envelope, $locked] = $this->lock($pending);
            $this->settleIfSpent($locked, $envelope, $actor);
        });
    }

    /**
     * Settle every spent pending request: the scheduler's half of expiry (hourly), and the safety
     * net for a draft changed by a path that did not reconcile.
     *
     * @return array{expired: int, invalidated: int}
     */
    public function sweep(): array
    {
        $counts = ['expired' => 0, 'invalidated' => 0];

        SendRequest::query()
            ->where('state', SendRequestState::Pending->value)
            ->orderBy('id')
            ->with('envelope')
            ->chunkById(100, function ($requests) use (&$counts): void {
                foreach ($requests as $request) {
                    DB::transaction(function () use ($request, &$counts): void {
                        [$envelope, $locked] = $this->lock($request);

                        if ($this->settleIfSpent($locked, $envelope, null) !== null) {
                            $counts[$locked->refresh()->state === SendRequestState::Expired ? 'expired' : 'invalidated']++;
                        }
                    });
                }
            });

        return $counts;
    }

    /**
     * The request's state as it stands now, without writing anything: a pending request past its
     * time reads `expired`, and one whose draft no longer matches reads `invalidated`.
     *
     * @return array{state: SendRequestState, invalidated_reason: string|null}
     */
    public function status(SendRequest $request, ?Envelope $envelope = null): array
    {
        if ($request->state !== SendRequestState::Pending) {
            return ['state' => $request->state, 'invalidated_reason' => $request->invalidated_reason];
        }

        $verdict = $this->verdict($request, $envelope ?? $request->envelope);

        return $verdict === null
            ? ['state' => SendRequestState::Pending, 'invalidated_reason' => null]
            : ['state' => $verdict[0], 'invalidated_reason' => $verdict[1]];
    }

    /** The envelope's pending request, as stored; null when none is. */
    public function pendingFor(Envelope $envelope): ?SendRequest
    {
        return SendRequest::query()->where('pending_envelope_id', $envelope->getKey())->first();
    }

    /** The envelope's latest request, whatever its state; null when an agent never asked. */
    public function latestFor(Envelope $envelope): ?SendRequest
    {
        return SendRequest::query()
            ->where('envelope_id', $envelope->getKey())
            ->orderByDesc('id')
            ->with(['requestedBy', 'settledBy'])
            ->first();
    }

    /**
     * Pending requests in a workspace that `$viewer` may decide, oldest first: all of them for an
     * owner or administrator, their own agents' for anyone else. Ones that read as spent are left
     * out.
     *
     * @return list<SendRequest>
     */
    public function pendingVisibleTo(Workspace $workspace, User $viewer): array
    {
        $role = $workspace->roleFor($viewer);

        if ($role === null) {
            return [];
        }

        $query = SendRequest::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('state', SendRequestState::Pending->value)
            ->orderBy('id')
            ->with(['envelope', 'requestedBy'])
            ->limit(200);

        if (! self::decidesAll($role)) {
            $query->where('requested_by_user_id', $viewer->getKey());
        }

        return array_values(array_filter(
            $query->get()->all(),
            fn (SendRequest $request): bool => $this->status($request)['state'] === SendRequestState::Pending,
        ));
    }

    /** Whether `$user` sees this request and may decline it: the person asked for, or an owner or administrator. */
    public function maySee(SendRequest $request, User $user, Workspace $workspace): bool
    {
        $role = $workspace->roleFor($user);

        if ($role === null || $request->workspace_id !== $workspace->getKey()) {
            return false;
        }

        return self::decidesAll($role) || ($request->requested_by_user_id !== null && $request->requested_by_user_id === $user->getKey());
    }

    /** Whether `$user` may approve it: they see it, and they may send envelopes in this workspace. */
    public function mayApprove(SendRequest $request, User $user, Workspace $workspace): bool
    {
        return $this->maySee($request, $user, $workspace)
            && ($workspace->roleFor($user)?->can(WorkspacePermission::CreateEnvelopes) ?? false);
    }

    /** The envelope's request as its readers see it, including the digest an approver is shown. */
    public function digest(Envelope $envelope): array
    {
        return $this->content->describe($envelope);
    }

    public function ttlHours(): int
    {
        $hours = $this->config->get('esign.agents.send_request_ttl_hours');

        return is_numeric($hours) && (int) $hours > 0 ? (int) $hours : self::DEFAULT_TTL_HOURS;
    }

    private static function decidesAll(WorkspaceRole $role): bool
    {
        return in_array($role, [WorkspaceRole::Owner, WorkspaceRole::Admin], true);
    }

    private function open(Envelope $envelope, SendRequester $requester): SendRequest
    {
        /** @var Envelope $locked */
        $locked = Envelope::query()->whereKey($envelope->getKey())->lockForUpdate()->firstOrFail();

        if ($locked->state !== EnvelopeState::Draft) {
            throw IllegalTransition::envelope('send', $locked->state);
        }

        $existing = SendRequest::query()
            ->where('pending_envelope_id', $locked->getKey())
            ->lockForUpdate()
            ->first();

        if ($existing instanceof SendRequest) {
            return $existing;
        }

        $now = CarbonImmutable::now();
        $request = SendRequest::query()->create([
            'workspace_id' => $locked->workspace_id,
            'envelope_id' => $locked->getKey(),
            'pending_envelope_id' => $locked->getKey(),
            'state' => SendRequestState::Pending,
            'content_sha256' => $this->content->sha256($locked),
            'envelope_version' => $locked->version,
            'requested_via' => $requester->via,
            'requested_by_user_id' => $requester->person?->getKey(),
            'oauth_client_id' => $requester->clientId,
            'oauth_client_name' => $requester->clientName,
            'service_credential_id' => $requester->credential?->getKey(),
            'service_credential_label' => $requester->credential?->label,
            'requested_at' => $now,
            'expires_at' => $now->addHours($this->ttlHours()),
        ]);

        $actor = $requester->person !== null
            ? AuditActor::user($requester->person)
            : AuditActor::system('integration.native credential '.$requester->credential?->prefix);

        $told = $this->notifier->requested($request);

        $this->audit->record($actor, self::ACTION_REQUESTED, $locked, [
            ...$this->describe($request, $locked),
            'content_sha256' => $request->content_sha256,
            'expires_at' => $request->expires_at->toIso8601String(),
            'requested_via' => $requester->via,
            'service_credential' => $requester->credential?->prefix,
            'notified' => count($told),
        ]);

        return $request;
    }

    /**
     * The envelope's row and then the request's, both locked, re-read as committed.
     *
     * @return array{0: Envelope, 1: SendRequest}
     */
    private function lock(SendRequest $request): array
    {
        /** @var Envelope $envelope */
        $envelope = Envelope::query()->whereKey($request->envelope_id)->lockForUpdate()->firstOrFail();
        /** @var SendRequest $locked */
        $locked = SendRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

        return [$envelope, $locked];
    }

    /**
     * If the locked request is not pending, or is spent, settle what needs settling and return the
     * refusal to give; null when it is pending and still describes the draft.
     */
    private function settleIfSpent(SendRequest $locked, Envelope $envelope, ?AuditActor $actor): ?ApiException
    {
        if ($locked->state !== SendRequestState::Pending) {
            return self::notPending($locked);
        }

        $verdict = $this->verdict($locked, $envelope);

        if ($verdict === null) {
            return null;
        }

        [$state, $reason] = $verdict;
        $this->settle($locked, $state, ['invalidated_reason' => $reason]);

        $this->audit->record(
            $actor ?? AuditActor::system('agents.send_requests'),
            $state === SendRequestState::Expired ? self::ACTION_EXPIRED : self::ACTION_INVALIDATED,
            $envelope,
            [
                ...$this->describe($locked, $envelope),
                'reason' => $reason,
                'expires_at' => $locked->expires_at->toIso8601String(),
            ],
        );

        return self::notPending($locked->refresh());
    }

    /**
     * Why a pending request is spent, or null while it still stands.
     *
     * @return array{0: SendRequestState, 1: string|null}|null
     */
    private function verdict(SendRequest $request, Envelope $envelope): ?array
    {
        if ($envelope->state !== EnvelopeState::Draft) {
            return [
                SendRequestState::Invalidated,
                $envelope->sent_at !== null ? SendRequest::INVALIDATED_ENVELOPE_SENT : SendRequest::INVALIDATED_ENVELOPE_CLOSED,
            ];
        }

        if (! hash_equals($request->content_sha256, $this->content->sha256($envelope))) {
            return [SendRequestState::Invalidated, SendRequest::INVALIDATED_DRAFT_CHANGED];
        }

        if ($request->isOverdue()) {
            return [SendRequestState::Expired, null];
        }

        return null;
    }

    /**
     * Move a locked request out of `pending`, as a compare-and-swap: if anything settled it in the
     * meantime, no row matches and this one loses.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws ApiException
     */
    private function settle(SendRequest $locked, SendRequestState $to, array $attributes = []): void
    {
        $now = CarbonImmutable::now();
        $updated = SendRequest::query()
            ->whereKey($locked->getKey())
            ->where('state', SendRequestState::Pending->value)
            ->update([
                ...$attributes,
                'state' => $to->value,
                'pending_envelope_id' => null,
                'settled_at' => $now,
                'updated_at' => $now,
            ]);

        if ($updated !== 1) {
            throw self::notPending($locked->refresh());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(SendRequest $request, Envelope $envelope): array
    {
        return [
            'envelope' => $envelope->public_id,
            'send_request' => $request->public_id,
            'requested_by' => $request->requestedBy?->getKey() === null ? null : (string) $request->requestedBy->getKey(),
            'oauth_client_name' => $request->oauth_client_name,
            'service_credential_label' => $request->service_credential_label,
        ];
    }

    private static function stale(SendRequest $request): ApiException
    {
        return ApiException::of(
            ErrorCode::Conflict,
            'The draft has changed since this request was shown to you. Nothing was sent; open the agreement again to see it as it is now.',
            ['reason' => 'stale_digest', 'state' => $request->state->value],
        );
    }

    private static function notPending(SendRequest $request): ApiException
    {
        $message = match ($request->state) {
            SendRequestState::Approved => 'This request was already approved, and the agreement sent.',
            SendRequestState::Declined => 'This request was already declined.',
            SendRequestState::Expired => 'This request expired before anyone decided it. The agent can ask again.',
            SendRequestState::Invalidated => 'The draft changed, or was sent or discarded, after the agent asked, so this request no longer stands. The agent can ask again.',
            SendRequestState::Pending => 'This request is still waiting.',
        };

        return ApiException::of(ErrorCode::Conflict, $message, ['reason' => 'not_pending', 'state' => $request->state->value]);
    }
}

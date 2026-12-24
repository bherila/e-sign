<?php

declare(strict_types=1);

namespace App\Domain\Integration\SendRequests;

use App\Domain\Delivery\Mail\ChecksQueuedMail;
use App\Domain\Delivery\Mail\QueuedMailCheck;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Domain\Signing\Models\Envelope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * An agent's request to send one draft, waiting for a person (issue #252).
 *
 * Only {@see SendRequests} writes these rows, and only it moves `state`: a request is settled
 * under a lock on its row by a compare-and-swap from `pending`, so of approve, decline, expire and
 * invalidate exactly one ever wins. `content_sha256` pins the draft as it was when the agent
 * asked ({@see SendRequestContent}); what a person approves is that and nothing else.
 *
 * Who asked is either a person with the OAuth client acting for them (`requested_by_user_id`,
 * `oauth_client_id`, `oauth_client_name`) or a service credential (`service_credential_id`, and
 * its label at the time). `requested_via` is `mcp` or `rest`.
 *
 * @property int $id
 * @property string $public_id
 * @property int $workspace_id
 * @property int $envelope_id
 * @property int|null $pending_envelope_id
 * @property SendRequestState $state
 * @property string $content_sha256
 * @property int $envelope_version
 * @property string $requested_via
 * @property int|null $requested_by_user_id
 * @property string|null $oauth_client_id
 * @property string|null $oauth_client_name
 * @property int|null $service_credential_id
 * @property string|null $service_credential_label
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $settled_at
 * @property int|null $settled_by_user_id
 * @property string|null $decline_reason
 * @property string|null $invalidated_reason
 * @property-read Envelope $envelope
 * @property-read Workspace $workspace
 * @property-read User|null $requestedBy
 * @property-read User|null $settledBy
 * @property-read ServiceCredential|null $serviceCredential
 */
class SendRequest extends Model implements ChecksQueuedMail
{
    /** Asked over the MCP endpoint (send_envelope). */
    public const VIA_MCP = 'mcp';

    /** Asked over the REST API (`POST /envelopes/{envelope}/send`). */
    public const VIA_REST = 'rest';

    /** Why a request was invalidated: the draft's content changed after it was asked. */
    public const INVALIDATED_DRAFT_CHANGED = 'draft_changed';

    /** The envelope was sent some other way, by someone allowed to send it. */
    public const INVALIDATED_ENVELOPE_SENT = 'envelope_sent';

    /** The draft was discarded or the envelope otherwise left `draft` without being sent. */
    public const INVALIDATED_ENVELOPE_CLOSED = 'envelope_closed';

    public const MAX_DECLINE_REASON_LENGTH = 500;

    protected $table = 'envelope_send_requests';

    protected $fillable = [
        'workspace_id',
        'envelope_id',
        'pending_envelope_id',
        'state',
        'content_sha256',
        'envelope_version',
        'requested_via',
        'requested_by_user_id',
        'oauth_client_id',
        'oauth_client_name',
        'service_credential_id',
        'service_credential_label',
        'requested_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'state' => SendRequestState::class,
            'envelope_version' => 'integer',
            'requested_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(static function (self $request): void {
            if (($request->public_id ?? '') === '') {
                $request->public_id = (string) Str::ulid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return BelongsTo<Envelope, $this> */
    public function envelope(): BelongsTo
    {
        return $this->belongsTo(Envelope::class);
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function settledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'settled_by_user_id');
    }

    /** @return BelongsTo<ServiceCredential, $this> */
    public function serviceCredential(): BelongsTo
    {
        return $this->belongsTo(ServiceCredential::class);
    }

    /**
     * Whether a person's agent asked, rather than a service credential. The client's id is kept
     * even if the person's account is later deleted, so it still answers.
     */
    public function askedByPerson(): bool
    {
        return $this->requested_by_user_id !== null || $this->oauth_client_id !== null;
    }

    /** Pending, and its own clock has run out: the next look settles it as `expired`. */
    public function isOverdue(?CarbonImmutable $now = null): bool
    {
        return $this->state === SendRequestState::Pending && $this->expires_at->lte($now ?? CarbonImmutable::now());
    }

    /**
     * Who asked, in words a person reads: "Dana's agent (Example Client)", or the service
     * credential's label.
     */
    public function requesterLabel(): string
    {
        if ($this->askedByPerson()) {
            $name = trim((string) ($this->requestedBy?->name ?? ''));
            $client = trim((string) ($this->oauth_client_name ?? ''));
            $who = $name === '' ? 'A person' : $name;

            return $client === '' ? "{$who}'s agent" : "{$who}'s agent ({$client})";
        }

        $label = trim((string) ($this->service_credential_label ?? ''));

        return $label === '' ? 'A service credential' : "Service credential \"{$label}\"";
    }

    /**
     * Told while it can still be decided, and to those who are in the workspace now: its owners
     * and administrators, and the member the agent acts for ({@see SendRequestNotifier}).
     */
    public function reasonToWithdrawMailTo(string $address): ?string
    {
        if (! $this->state->isPending() || $this->expires_at->lte(CarbonImmutable::now())) {
            return QueuedMailCheck::REQUEST_CLOSED;
        }

        return WorkspaceMembership::query()
            ->where('workspace_id', $this->workspace_id)
            ->where(fn (Builder $query) => $query
                ->whereIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value])
                ->orWhere('user_id', $this->requested_by_user_id))
            ->with('user')
            ->get()
            ->contains(fn (WorkspaceMembership $member): bool => QueuedMailCheck::sameAddress($member->user?->email, $address))
                ? null
                : QueuedMailCheck::NOT_IN_AUDIENCE;
    }
}

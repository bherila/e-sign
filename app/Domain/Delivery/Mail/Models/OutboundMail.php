<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Mail\Models;

use App\Domain\Delivery\Mail\MailContext;
use App\Domain\Delivery\Mail\MailEventSource;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\MailState;
use App\Domain\Delivery\Relay\RelayLease;
use App\Domain\Identity\Models\Workspace;
use Carbon\CarbonImmutable;
use Database\Factories\OutboundMailFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One transactional message, and everything known about what happened to it.
 *
 * State transitions go through the methods here rather than mass assignment, because every
 * one of them has to move `state_changed_at` with it — an outbox whose state and timestamp
 * can disagree cannot answer "how long has this been stuck", which is the only question the
 * backlog probe asks.
 *
 * @property int $id
 * @property string $public_id
 * @property int|null $workspace_id
 * @property MailKind $kind
 * @property string $to_email
 * @property string|null $to_name
 * @property string $subject
 * @property array<string, mixed> $context
 * @property string|null $message_id
 * @property MailState $state
 * @property Carbon $state_changed_at
 * @property int $attempts
 * @property string|null $last_error
 * @property string|null $mailer
 * @property string|null $related_type
 * @property string|null $related_id
 * @property int|null $resent_from_id
 * @property CarbonImmutable|null $lease_expires_at
 * @property CarbonImmutable|null $claimed_at
 */
class OutboundMail extends Model
{
    /** @use HasFactory<OutboundMailFactory> */
    use HasFactory;

    protected $fillable = [
        'workspace_id',
        'kind',
        'to_email',
        'to_name',
        'subject',
        'context',
        'state',
        'state_changed_at',
        'lease_expires_at',
        'related_type',
        'related_id',
        'resent_from_id',
    ];

    /**
     * Mirrors the column default so a freshly created instance reports 0 attempts rather
     * than null before it has been reloaded. The database default stays in the migration;
     * this is about the in-memory model being honest immediately.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'attempts' => 0,
    ];

    /**
     * The claim this model took in {@see claimForSending()}, as stored, kept apart from the
     * attributes: a reload after a refused settlement must not swap it for a replacement's.
     */
    private ?string $sendingClaim = null;

    protected function casts(): array
    {
        return [
            'kind' => MailKind::class,
            'state' => MailState::class,
            'context' => 'array',
            'state_changed_at' => 'datetime',
            'attempts' => 'integer',
            'lease_expires_at' => 'immutable_datetime',
            'claimed_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $mail): void {
            if (($mail->public_id ?? '') === '') {
                $mail->public_id = (string) Str::ulid();
            }
        });
    }

    /** Bind route parameters on the public identifier, never the autoincrement id. */
    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return HasMany<OutboundMailEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(OutboundMailEvent::class);
    }

    /**
     * Whatever caused this message. Unconstrained on purpose: the outbox does not need to
     * know what an envelope is to mail about one.
     *
     * @return MorphTo<Model, $this>
     */
    public function related(): MorphTo
    {
        return $this->morphTo('related');
    }

    /** @return BelongsTo<OutboundMail, $this> */
    public function resentFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'resent_from_id');
    }

    public function mailContext(): MailContext
    {
        return MailContext::fromArray($this->context);
    }

    /**
     * A transport accepted the bytes and named the message. This is the strongest thing the
     * application can say on its own; it is not delivery.
     */
    /**
     * Record the hand-over to the transport. Returns false, writing nothing, when this worker's
     * claim was taken over meanwhile (see {@see saveUnderClaim()}).
     */
    public function markSentToProvider(string $mailer, ?string $messageId): bool
    {
        $this->mailer = $mailer;
        $this->message_id = $messageId;
        $this->last_error = null;
        $this->forgetOneTimeCode();
        $this->state = MailState::SentToProvider;
        $this->state_changed_at = Carbon::now();

        return $this->saveUnderClaim();
    }

    /**
     * Save an attempt's outcome only while the row is still `queued` under the claim this
     * model took.
     *
     * A worker that stalled past its lease may resume after the relay's replacement has sent
     * the message and the provider has reported on it. Written unconditionally, its outcome
     * would overwrite the replacement's Message-ID, so later feedback could no longer find the
     * row, and would move a delivered, bounced or complained message back to
     * `sent_to_provider` or put a stale error on it. Under a claim that is no longer the row's,
     * nothing is written and the model is reloaded to what the row now holds.
     *
     * A model that never took a claim writes as before.
     */
    private function saveUnderClaim(): bool
    {
        $claim = $this->sendingClaim;

        if ($claim === null) {
            $this->save();

            return true;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $updated = self::query()
            ->whereKey($this->getKey())
            ->where('state', MailState::Queued->value)
            ->where('claimed_at', $claim)
            ->toBase()
            ->update($this->getDirty());

        if ($updated !== 1) {
            $this->refresh();

            return false;
        }

        $this->syncOriginal();

        return true;
    }

    /**
     * Drop the one-time code from the persisted context once the message has gone.
     *
     * The outbox renders from a persisted context — that is what makes delivery survive a
     * crash — so a live code has to sit in this column between enqueue and send. What it did
     * *not* have to do is sit there afterwards. `outbound_mails` has no pruner, and
     * `RecipientEraser` rewrites contact data rather than credentials, so every code ever
     * mailed was readable in the database and in every backup, indefinitely — while the
     * documentation said "for the ten minutes it is worth anything" and "until that row is
     * pruned" (docs/security/review-2026-09.md finding D-4).
     *
     * Dropped on the way out rather than on a timer, because the code is needed for exactly
     * as long as a render might still happen. A retry before a successful send still has it;
     * `resend()` mints a fresh row from a fresh context. What remains is the residual the
     * threat model actually names: a code is readable while the message is queued, which is
     * seconds to a cron interval, and an operator reading the database during that window is
     * the host-administrator case that is out of scope for this evidence model.
     */
    private function forgetOneTimeCode(): void
    {
        $context = $this->context;

        if (! is_array($context) || ($context['otp_code'] ?? null) === null) {
            return;
        }

        $context['otp_code'] = null;
        $this->context = $context;
    }

    /**
     * An attempt raised a transport error and the queue will try again. The state stays
     * `queued`, because that is what is true: nothing has been handed over successfully.
     *
     * @param  string  $redactedError  Already through MailErrorRedactor.
     */
    public function recordAttemptFailure(string $mailer, string $redactedError): bool
    {
        $this->mailer = $mailer;
        $this->last_error = $redactedError;
        $this->state_changed_at = Carbon::now();

        return $this->saveUnderClaim();
    }

    /**
     * @param  string  $redactedError  Already through MailErrorRedactor.
     */
    /**
     * The queue gave up on a job for this message. Returns false, writing nothing, while
     * another worker holds a live claim on it: a job whose lease ran out may exhaust its
     * retries after the relay's replacement has started sending, and that replacement's
     * outcome is the one to record. A claim older than the lease belongs to nobody alive.
     */
    public function markFailed(string $redactedError): bool
    {
        $now = CarbonImmutable::now();

        $updated = self::query()
            ->whereKey($this->getKey())
            ->where('state', MailState::Queued->value)
            ->where(fn (Builder $query) => $query
                ->whereNull('claimed_at')
                ->orWhere('claimed_at', '<=', RelayLease::cutoff($now))
                ->when($this->sendingClaim !== null, fn (Builder $mine) => $mine->orWhere('claimed_at', $this->sendingClaim)))
            ->toBase()
            ->update([
                'state' => MailState::Failed->value,
                'last_error' => $redactedError,
                'state_changed_at' => $now,
                'updated_at' => $now,
            ]);

        $this->refresh();

        return $updated === 1;
    }

    /**
     * Take this message for one send attempt, or learn that a live worker already has.
     *
     * A compare-and-swap rather than a read, because the relay may dispatch a message
     * again once its lease runs out and the original job may only have been slow: two
     * workers holding the same `queued` row must not both hand it to a transport. A claim
     * older than the lease belongs to a worker that died mid-send, and is taken over.
     */
    public function claimForSending(): bool
    {
        $now = CarbonImmutable::now();

        $claimed = self::query()
            ->whereKey($this->getKey())
            ->where('state', MailState::Queued->value)
            ->where(fn (Builder $query) => $query
                ->whereNull('claimed_at')
                ->orWhere('claimed_at', '<=', RelayLease::cutoff($now)))
            ->toBase()
            ->update(['claimed_at' => $now, 'lease_expires_at' => RelayLease::from($now)]);

        if ($claimed !== 1) {
            return false;
        }

        $this->forceFill(['claimed_at' => $now, 'lease_expires_at' => RelayLease::from($now)]);
        $this->syncOriginalAttributes(['claimed_at', 'lease_expires_at']);
        $this->sendingClaim = $this->getRawOriginal('claimed_at');

        return true;
    }

    /**
     * Give the claim back after an attempt the queue will retry.
     *
     * The queue owns the retry and waits `$retryInSeconds` before it; the lease is pushed
     * past that wait so the relay does not mistake a message in its backoff for a stranded
     * one.
     *
     * Only a claim this attempt still holds is given back. A worker that stalled past its lease
     * may have been replaced by a relay dispatch that claimed the row afresh; clearing that live
     * claim would let this attempt's queued retry send alongside it. The claim's timestamp is
     * its token: a takeover only happens a full lease after the claim it replaces, so the two
     * never share one.
     */
    public function releaseClaim(int $retryInSeconds): void
    {
        if ($this->sendingClaim === null) {
            return;
        }

        $now = CarbonImmutable::now();

        self::query()
            ->whereKey($this->getKey())
            ->where('claimed_at', $this->sendingClaim)
            ->toBase()
            ->update([
                'claimed_at' => null,
                'lease_expires_at' => RelayLease::from($now->addSeconds(max(0, $retryInSeconds))),
            ]);
    }

    public function recordAttemptStarted(): void
    {
        $this->increment('attempts');
    }

    /**
     * Apply provider feedback. Returns whether the state actually moved, so a caller can
     * tell a genuine transition from a duplicate or out-of-order webhook without inspecting
     * the row twice.
     */
    public function applyFeedbackState(MailState $state, ?Carbon $at = null): bool
    {
        if (! $state->supersedes($this->state)) {
            return false;
        }

        $this->state = $state;
        $this->state_changed_at = $at ?? Carbon::now();
        $this->save();

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $payload  Already redacted by the caller.
     */
    public function recordEvent(
        MailEventSource $source,
        string $event,
        ?array $payload = null,
        ?Carbon $occurredAt = null,
    ): OutboundMailEvent {
        return $this->events()->create([
            'source' => $source,
            'event' => $event,
            'message_id' => $this->message_id,
            'payload' => $payload,
            'occurred_at' => $occurredAt ?? Carbon::now(),
        ]);
    }

    /**
     * @param  Builder<OutboundMail>  $query
     * @return Builder<OutboundMail>
     */
    public function scopeInState(Builder $query, MailState $state): Builder
    {
        return $query->where('state', $state->value);
    }

    /**
     * @param  Builder<OutboundMail>  $query
     * @return Builder<OutboundMail>
     */
    public function scopeForMessageId(Builder $query, string $messageId): Builder
    {
        return $query->where('message_id', $messageId);
    }

    protected static function newFactory(): Factory
    {
        return OutboundMailFactory::new();
    }
}

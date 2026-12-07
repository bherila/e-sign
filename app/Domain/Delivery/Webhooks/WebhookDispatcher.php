<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Webhooks;

use App\Domain\Delivery\Relay\RelayLease;
use App\Domain\Delivery\Webhooks\Jobs\DeliverWebhook;
use App\Domain\Delivery\Webhooks\Models\OutboxEvent;
use App\Domain\Delivery\Webhooks\Models\WebhookDelivery;
use App\Domain\Delivery\Webhooks\Models\WebhookEndpoint;
use App\Domain\Evidence\Retention\Exceptions\RestoreDrillActive;
use App\Domain\Evidence\Retention\RestoreDrill;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns a recorded event into attempts, and keeps an endpoint's health up to
 * date as those attempts settle.
 *
 * Fan-out is deliberately narrow: an endpoint receives an event only if it is
 * enabled and its filter names the event. A disabled endpoint is not queued
 * and silently dropped later — no row is created for it at all, so the delivery
 * history does not fill with attempts that were never going to be made.
 *
 * Nothing is queued at all while `ESIGN_RESTORE_DRILL` is set. A restored copy
 * inherits the endpoint URLs of the instance it was copied from, and a drill
 * that POSTs completion events at a production consumer has told that consumer
 * agreements completed twice. The guard is on {@see queueAttempt()}, the single
 * point every one of fan-out, replay, and retry passes through, and the
 * delivery job checks again before it puts anything on the wire — a restored
 * database already holds pending deliveries queued before the backup was taken.
 * See {@see RestoreDrill}.
 *
 * **Idempotent by (event, endpoint, attempt).** Fan-out may run more than once for
 * one event — the fast-path job, the relay (`esign:delivery:relay`), a queue retry
 * of a job that died — and must create each first attempt exactly once. So an
 * attempt row is written with an insert that ignores the existing unique key, and
 * only the call that actually wrote the row dispatches its job; a row that
 * already existed is the relay's to recover if its job was lost. Fan-out itself
 * runs in one transaction that also stamps `outbox_events.fanned_out_at`, so an
 * event is either fanned out to every endpoint or to none.
 */
final class WebhookDispatcher
{
    public function __construct(
        private readonly RetrySchedule $schedule,
        private readonly AuditRecorder $audit,
        private readonly RestoreDrill $restoreDrill,
        private readonly int $autoDisableAfter,
        private readonly ?string $queue = null,
    ) {}

    /**
     * Create the first attempt for every endpoint that wants this event.
     *
     * Returns the first attempts this call created. An event that is already fanned
     * out returns an empty list and changes nothing, which is what makes a second
     * call — a duplicate job, the relay reaching an event the fast path also
     * reached — safe.
     *
     * The endpoints are the ones that existed when the event was recorded and are
     * enabled now. Fan-out normally runs seconds after the commit and the
     * distinction never shows; when the relay recovers an event late, it must not
     * deliver it to an endpoint created after the fact, which never asked for it.
     *
     * @return list<WebhookDelivery>
     *
     * @throws RestoreDrillActive When this instance is a restored copy.
     */
    public function fanOut(OutboxEvent $event): array
    {
        return $this->fanOutIfPending($event) ?? [];
    }

    /**
     * {@see fanOut()}, telling an event this call fanned out (the attempts it created, possibly
     * none) apart from one that was already fanned out (null).
     *
     * @return list<WebhookDelivery>|null
     *
     * @throws RestoreDrillActive When this instance is a restored copy.
     */
    public function fanOutIfPending(OutboxEvent $event): ?array
    {
        $this->restoreDrill->assertNotDrilling('to queue a webhook delivery');

        return DB::transaction(function () use ($event): ?array {
            // The claim: whoever stamps the row fans it out. A concurrent caller waits on
            // the row lock and then finds it already stamped.
            $claimed = DB::table('outbox_events')
                ->where('id', $event->getKey())
                ->whereNull('fanned_out_at')
                ->update(['fanned_out_at' => CarbonImmutable::now()]);

            if ($claimed !== 1) {
                return null;
            }

            $endpoints = WebhookEndpoint::query()
                ->enabled()
                ->where('workspace_id', $event->workspace_id)
                ->when($event->created_at !== null, fn ($query) => $query->where('created_at', '<=', $event->created_at))
                ->orderBy('id')
                ->get()
                ->filter(fn (WebhookEndpoint $endpoint): bool => $endpoint->wants($event->event_name));

            $deliveries = [];

            foreach ($endpoints as $endpoint) {
                $delivery = $this->queueAttempt($event, $endpoint, attempt: 1, dueAt: CarbonImmutable::now());

                if ($delivery->wasRecentlyCreated) {
                    $deliveries[] = $delivery;
                }
            }

            return $deliveries;
        });
    }

    /**
     * Re-deliver an already recorded event.
     *
     * A replay is a new attempt, never a new event: the row gets the next
     * attempt number, its own attempt identity, and a fresh signature
     * timestamp, while the event identity a receiver deduplicates on is
     * unchanged. That is what makes replay safe to hand an administrator — an
     * idempotent receiver will recognise the event it already processed.
     *
     * @return list<WebhookDelivery>
     */
    public function replay(OutboxEvent $event, ?WebhookEndpoint $only = null): array
    {
        $endpoints = $only !== null
            ? collect([$only])
            : WebhookEndpoint::query()
                ->enabled()
                ->where('workspace_id', $event->workspace_id)
                ->get()
                ->filter(fn (WebhookEndpoint $endpoint): bool => $endpoint->wants($event->event_name));

        $deliveries = [];

        foreach ($endpoints as $endpoint) {
            if (! $endpoint->isEnabled()) {
                continue;
            }

            $deliveries[] = $this->queueAttempt(
                $event,
                $endpoint,
                attempt: $this->nextAttemptNumber($event, $endpoint),
                dueAt: CarbonImmutable::now(),
            );
        }

        return $deliveries;
    }

    /**
     * When the attempt after this one is due, or null when the schedule is out.
     */
    public function nextAttemptAt(int $failedAttempt): ?CarbonImmutable
    {
        $delay = $this->schedule->delayAfterAttempt($failedAttempt);

        return $delay === null ? null : CarbonImmutable::now()->addSeconds($delay);
    }

    public function queueRetry(WebhookDelivery $failed, CarbonImmutable $dueAt): WebhookDelivery
    {
        return $this->queueAttempt(
            $failed->event,
            $failed->endpoint,
            attempt: $failed->attempt + 1,
            dueAt: $dueAt,
        );
    }

    /**
     * A delivered event clears the endpoint's failure streak.
     */
    public function registerSuccess(WebhookEndpoint $endpoint): void
    {
        if ($endpoint->consecutive_failures === 0) {
            return;
        }

        $endpoint->consecutive_failures = 0;
        $endpoint->save();
    }

    /**
     * An event we have given up on advances the streak, and enough of them
     * disable the endpoint with a reason an operator can read.
     */
    public function registerFailure(WebhookEndpoint $endpoint): void
    {
        $endpoint->consecutive_failures++;

        if ($endpoint->isEnabled() && $endpoint->consecutive_failures >= $this->autoDisableAfter) {
            $endpoint->disabled_at = CarbonImmutable::now();
            $endpoint->disabled_reason = 'Auto-disabled after '.$endpoint->consecutive_failures.
                ' consecutive undeliverable events. Fix the receiver, then re-enable and replay.';

            $endpoint->save();

            $this->audit->record(
                AuditActor::system('webhook-delivery'),
                'webhook.endpoint.auto_disabled',
                $endpoint,
                [
                    'endpoint' => $endpoint->public_id,
                    'consecutive_failures' => $endpoint->consecutive_failures,
                ],
            );

            return;
        }

        $endpoint->save();
    }

    /**
     * Write one attempt and dispatch its job, or find the attempt that already exists.
     *
     * `insertOrIgnore` on the (event, endpoint, attempt) key rather than a create
     * that throws: a fan-out resumed after a crash, a retry the relay recovers, and
     * a replay racing another replay all reach a row that may already be there,
     * and the right answer is that row, not an exception that stops the loop
     * before the endpoints after it. The returned model's `wasRecentlyCreated`
     * says which happened.
     *
     * The job is dispatched after the surrounding commit, and only for a row this
     * call wrote. If the process dies before it is dispatched, the row is pending
     * with a lease that runs out, and the relay dispatches it.
     *
     * @throws RestoreDrillActive When this instance is a restored copy.
     */
    private function queueAttempt(
        OutboxEvent $event,
        WebhookEndpoint $endpoint,
        int $attempt,
        CarbonImmutable $dueAt,
    ): WebhookDelivery {
        $this->restoreDrill->assertNotDrilling('to queue a webhook delivery');

        $now = CarbonImmutable::now();

        $inserted = DB::table('webhook_deliveries')->insertOrIgnore([
            'public_id' => (string) Str::ulid(),
            'outbox_event_id' => $event->getKey(),
            'webhook_endpoint_id' => $endpoint->getKey(),
            'attempt' => $attempt,
            'state' => DeliveryState::Pending->value,
            'next_attempt_at' => $dueAt,
            // The fast path's job is presumed alive until a lease past the moment it is
            // due; a delayed retry is not stranded while it is still waiting.
            'lease_expires_at' => RelayLease::from($dueAt->max($now)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $delivery = WebhookDelivery::query()
            ->where('outbox_event_id', $event->getKey())
            ->where('webhook_endpoint_id', $endpoint->getKey())
            ->where('attempt', $attempt)
            ->sole();

        $delivery->wasRecentlyCreated = $inserted === 1;

        if ($delivery->wasRecentlyCreated) {
            $this->dispatchAttempt($delivery);
        }

        return $delivery;
    }

    /**
     * Hand an attempt to the queue, after the surrounding transaction commits.
     *
     * Also how the relay re-dispatches an attempt whose job was lost: the job claims
     * the row before it sends, so a second job for one attempt is a no-op, not a
     * second POST.
     */
    public function dispatchAttempt(WebhookDelivery $delivery): void
    {
        $job = DeliverWebhook::dispatch($delivery->getKey())
            ->onQueue($this->queue ?? (string) config('esign.delivery.webhooks.queue', 'default'))
            ->afterCommit();

        $dueAt = $delivery->next_attempt_at;

        if ($dueAt !== null && $dueAt->isFuture()) {
            $job->delay($dueAt);
        }
    }

    private function nextAttemptNumber(OutboxEvent $event, WebhookEndpoint $endpoint): int
    {
        $highest = WebhookDelivery::query()
            ->where('outbox_event_id', $event->getKey())
            ->where('webhook_endpoint_id', $endpoint->getKey())
            ->max('attempt');

        return ((int) $highest) + 1;
    }
}

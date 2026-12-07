<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Relay;

use App\Domain\Delivery\Events\EnvelopeMailIntents;
use App\Domain\Delivery\Mail\Jobs\SendOutboundMail;
use App\Domain\Delivery\Mail\MailEventSource;
use App\Domain\Delivery\Mail\MailState;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Delivery\Webhooks\DeliveryState;
use App\Domain\Delivery\Webhooks\Models\OutboxEvent;
use App\Domain\Delivery\Webhooks\Models\WebhookDelivery;
use App\Domain\Delivery\Webhooks\WebhookDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The durable half of delivery: reads the rows and recovers whatever the queue fast path
 * missed. Run every minute by `esign:delivery:relay` (routes/console.php).
 *
 * Every send starts the same way: a row is committed, and a job is dispatched after the
 * commit. That dispatch lives in memory, so a process that dies between the two leaves a
 * committed row and nothing coming for it. The rows are the source of truth; the job is only
 * the fast way to act on them. Five things can be left behind, and each pass here looks for
 * one:
 *
 * 1. **An event never fanned out** — `outbox_events.fanned_out_at` still null. Fanned out
 *    here, in-process, by the same {@see WebhookDispatcher::fanOut()} the job calls.
 * 2. **An envelope event whose mail was never written** — an unscheduled
 *    `envelope_mail_intents` row. Run here, in-process, by {@see EnvelopeMailIntents}.
 * 3. **A failed attempt whose retry was never written** — `failed` with a `next_attempt_at`
 *    and no next attempt. This release writes the two in one transaction, so only an
 *    earlier release can leave one; the successor is written here.
 * 4. **A pending attempt with no live job** — its lease ran out and no worker holds it.
 * 5. **A queued message with no live job** — the same, for mail.
 *
 * Passes 1 to 3 are idempotent by construction: each claims its row in the same transaction
 * that writes the result, or writes on a unique key that ignores a second writer. Passes 4
 * and 5 re-dispatch a job, so they claim each row first with a compare-and-swap on its lease;
 * two relays running at once claim disjoint rows. The job then claims the row again before it
 * sends, so the original job, if it was only slow, and the relay's copy cannot both send.
 *
 * Delivery stays at-least-once. A worker that dies after the receiver answered but before
 * the outcome was recorded is indistinguishable from one that died before sending, and the
 * relay sends again. That is why every webhook carries a stable event id
 * (`X-Esign-Event-Id`, and `id` in the body) for the receiver to deduplicate on.
 *
 * Nothing at all happens on a restored copy (`ESIGN_RESTORE_DRILL`); the command checks
 * before it calls in here.
 */
final readonly class DeliveryRelay
{
    public function __construct(
        private WebhookDispatcher $dispatcher,
        private EnvelopeMailIntents $mailIntents,
        private Config $config,
        private Cache $cache,
    ) {}

    public function run(?CarbonImmutable $now = null): RelayReport
    {
        $now ??= CarbonImmutable::now();
        $failures = 0;

        $events = $this->each($this->unfannedEventIds($now), function (int $id): bool {
            $event = OutboxEvent::query()->find($id);

            return $event !== null && $this->dispatcher->fanOutIfPending($event) !== null;
        }, $failures);

        $intents = $this->each(
            $this->unscheduledMailIntentIds($now),
            fn (int $id): bool => $this->mailIntents->run($id),
            $failures,
        );

        $retries = $this->each($this->orphanedRetryIds($now), function (int $id): bool {
            $failed = WebhookDelivery::query()->with(['event', 'endpoint'])->find($id);

            if ($failed === null || $failed->next_attempt_at === null) {
                return false;
            }

            return $this->dispatcher->queueRetry($failed, $failed->next_attempt_at)->wasRecentlyCreated;
        }, $failures);

        $deliveries = $this->each($this->strandedDeliveryIds($now), function (int $id) use ($now): bool {
            if (! $this->claimDelivery($id, $now)) {
                return false;
            }

            $this->dispatcher->dispatchAttempt(WebhookDelivery::query()->findOrFail($id));

            return true;
        }, $failures);

        $mail = $this->each($this->strandedMailIds($now), function (int $id) use ($now): bool {
            if (! $this->claimMail($id, $now)) {
                return false;
            }

            $mail = OutboundMail::query()->findOrFail($id);

            if ($mail->attempts >= $this->mailAttemptCeiling()) {
                // Settled here rather than dispatched: not counted as a re-dispatch.
                $this->giveUpOnMail($mail);

                return false;
            }

            $this->dispatchMail($mail);

            return true;
        }, $failures);

        return new RelayReport(
            eventsFannedOut: $events,
            mailIntentsScheduled: $intents,
            retriesWritten: $retries,
            deliveriesRedispatched: $deliveries,
            mailRedispatched: $mail,
            failures: $failures,
        );
    }

    /**
     * Pending attempts whose job is presumed lost: the lease has run out (or, for a row
     * written before leases existed, a lease has passed since it fell due) and no worker
     * holds a live claim.
     *
     * @return list<int>
     */
    public function strandedDeliveryIds(CarbonImmutable $now): array
    {
        /** @var list<int> */
        return $this->strandedDeliveries(WebhookDelivery::query(), $now)
            ->orderBy('next_attempt_at')
            ->orderBy('id')
            ->limit($this->batch())
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Take one stranded attempt for re-dispatch. A compare-and-swap on the same condition
     * that made it a candidate, so of two relays that both saw it, one wins.
     */
    public function claimDelivery(int $id, CarbonImmutable $now): bool
    {
        return $this->strandedDeliveries(WebhookDelivery::query()->whereKey($id), $now)
            ->toBase()
            ->update(['lease_expires_at' => RelayLease::from($now)]) === 1;
    }

    /**
     * Queued messages whose send job is presumed lost, by the same rule as
     * {@see strandedDeliveryIds()}. A row written before leases existed counts from when its
     * state last changed, which a failed attempt also moves.
     *
     * @return list<int>
     */
    public function strandedMailIds(CarbonImmutable $now): array
    {
        /** @var list<int> */
        return $this->strandedMail(OutboundMail::query(), $now)
            ->orderBy('id')
            ->limit($this->batch())
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    public function claimMail(int $id, CarbonImmutable $now): bool
    {
        return $this->strandedMail(OutboundMail::query()->whereKey($id), $now)
            ->toBase()
            ->update(['lease_expires_at' => RelayLease::from($now)]) === 1;
    }

    /**
     * Events committed at least a lease ago that nothing has fanned out. Younger ones are
     * left to the fast-path job, which is presumed to be on its way.
     *
     * @return list<int>
     */
    public function unfannedEventIds(CarbonImmutable $now): array
    {
        return $this->ids(
            DB::table('outbox_events')
                ->whereNull('fanned_out_at')
                ->where('created_at', '<=', RelayLease::cutoff($now))
        );
    }

    /**
     * @return list<int>
     */
    public function unscheduledMailIntentIds(CarbonImmutable $now): array
    {
        return $this->ids(
            DB::table('envelope_mail_intents')
                ->whereNull('scheduled_at')
                ->where('created_at', '<=', RelayLease::cutoff($now))
        );
    }

    /**
     * Failed attempts that promise a retry (`next_attempt_at` set) with no next attempt row,
     * settled at least a lease ago, within the lookback window.
     *
     * @return list<int>
     */
    public function orphanedRetryIds(CarbonImmutable $now): array
    {
        return $this->ids(self::orphanedRetries($now, $this->lookbackHours()), 'failed_attempt.id');
    }

    /**
     * The rows {@see orphanedRetryIds()} reads, for the backlog probe to count the same set.
     */
    public static function orphanedRetries(CarbonImmutable $now, int $lookbackHours): QueryBuilder
    {
        return DB::table('webhook_deliveries as failed_attempt')
            ->where('failed_attempt.state', DeliveryState::Failed->value)
            ->where('failed_attempt.next_attempt_at', '>=', $now->subHours(max(1, $lookbackHours)))
            ->where('failed_attempt.attempted_at', '<=', RelayLease::cutoff($now))
            ->whereNotExists(fn (QueryBuilder $successor) => $successor
                ->selectRaw('1')
                ->from('webhook_deliveries as successor')
                ->whereColumn('successor.outbox_event_id', 'failed_attempt.outbox_event_id')
                ->whereColumn('successor.webhook_endpoint_id', 'failed_attempt.webhook_endpoint_id')
                ->whereRaw('successor.attempt = failed_attempt.attempt + 1'));
    }

    public function lookbackHours(): int
    {
        return max(1, (int) $this->config->get('esign.delivery.relay.retry_lookback_hours', 168));
    }

    /**
     * @param  Builder<WebhookDelivery>  $query
     * @return Builder<WebhookDelivery>
     */
    private function strandedDeliveries(Builder $query, CarbonImmutable $now): Builder
    {
        $cutoff = RelayLease::cutoff($now);

        return $query
            ->where('state', DeliveryState::Pending->value)
            ->where(fn (Builder $lease) => $lease
                ->where('lease_expires_at', '<=', $now)
                ->orWhere(fn (Builder $legacy) => $legacy
                    ->whereNull('lease_expires_at')
                    ->where('next_attempt_at', '<=', $cutoff)))
            ->where(fn (Builder $claim) => $claim
                ->whereNull('claimed_at')
                ->orWhere('claimed_at', '<=', $cutoff));
    }

    /**
     * @param  Builder<OutboundMail>  $query
     * @return Builder<OutboundMail>
     */
    private function strandedMail(Builder $query, CarbonImmutable $now): Builder
    {
        $cutoff = RelayLease::cutoff($now);

        return $query
            ->where('state', MailState::Queued->value)
            ->where(fn (Builder $lease) => $lease
                ->where('lease_expires_at', '<=', $now)
                ->orWhere(fn (Builder $legacy) => $legacy
                    ->whereNull('lease_expires_at')
                    ->where('state_changed_at', '<=', $cutoff)))
            ->where(fn (Builder $claim) => $claim
                ->whereNull('claimed_at')
                ->orWhere('claimed_at', '<=', $cutoff));
    }

    /**
     * Dispatch a send again, first releasing the unique lock a dead process may still hold.
     *
     * {@see SendOutboundMail} is `ShouldBeUnique`, and the lock is taken when the job is
     * dispatched — inside the caller's transaction, before the after-commit push. A process
     * that died in between holds that lock until `uniqueFor()` runs out, six hours, and a
     * plain dispatch here would be silently dropped for all of it. The relay has already
     * claimed the row, and the job claims it again before sending, so releasing the lock
     * cannot let two sends through.
     */
    /**
     * A stranded message that has used up its attempts. Each worker that took it stopped
     * without recording an outcome (a send job's own failures release the row, and its last
     * one fails it), so the next dispatch would very likely end the same way.
     */
    private function giveUpOnMail(OutboundMail $mail): bool
    {
        $reason = sprintf('Gave up after %d send attempts that recorded no outcome.', $mail->attempts);

        if (! $mail->markFailed($reason)) {
            return false;
        }

        $mail->recordEvent(MailEventSource::App, 'failed', [
            'attempts' => $mail->attempts,
            'error' => $reason,
        ]);

        return true;
    }

    private function mailAttemptCeiling(): int
    {
        return max(1, (int) $this->config->get('esign.delivery.relay.mail_attempt_ceiling', 10));
    }

    private function dispatchMail(OutboundMail $mail): void
    {
        $job = new SendOutboundMail($mail->public_id);

        (new UniqueLock($this->cache))->release($job);

        SendOutboundMail::dispatch($mail->public_id)
            ->onQueue((string) $this->config->get('esign.mail.queue', 'mail'));
    }

    /**
     * @return list<int>
     */
    private function ids(QueryBuilder $query, string $column = 'id'): array
    {
        /** @var list<int> */
        return $query
            ->orderBy($column)
            ->limit($this->batch())
            ->pluck($column)
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Apply one step to each row, and count the rows it acted on. One row that throws is
     * reported and skipped, never allowed to stop the rows behind it.
     *
     * @param  list<int>  $ids
     * @param  callable(int): bool  $step
     */
    private function each(array $ids, callable $step, int &$failures): int
    {
        $acted = 0;

        foreach ($ids as $id) {
            try {
                if ($step($id)) {
                    $acted++;
                }
            } catch (Throwable $exception) {
                $failures++;
                report($exception);
            }
        }

        return $acted;
    }

    private function batch(): int
    {
        return max(1, (int) $this->config->get('esign.delivery.relay.batch', 200));
    }
}

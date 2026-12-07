<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Webhooks;

use App\Domain\Delivery\Relay\DeliveryRelay;
use App\Domain\Delivery\Webhooks\Models\WebhookDelivery;
use App\Domain\Delivery\Webhooks\Models\WebhookEndpoint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reads the outbox's operational state.
 *
 * "Backlog" means attempts that are due and have not run. A retry scheduled for
 * twelve hours from now is not a backlog — counting it as one would make a
 * healthy instance with one broken receiver look like a stalled queue, which is
 * how alerting gets ignored.
 *
 * Delivery rows are not the whole picture. An event whose fan-out was lost has no
 * delivery row at all, and a failed attempt whose successor was never written
 * looks settled; both are work that should have happened and has not, so both
 * are counted, from the same queries the relay (`esign:delivery:relay`) acts on.
 */
final class WebhookBacklog
{
    public function snapshot(?CarbonImmutable $now = null): BacklogSnapshot
    {
        $now ??= CarbonImmutable::now();
        $since = $now->subDay();

        $oldestOverdue = WebhookDelivery::query()->overdue($now)->min('next_attempt_at');
        $oldestUnfanned = DB::table('outbox_events')->whereNull('fanned_out_at')->min('created_at');
        $orphanedRetries = DeliveryRelay::orphanedRetries(
            $now,
            (int) config('esign.delivery.relay.retry_lookback_hours', 168),
        );
        $oldestOrphanedRetry = (clone $orphanedRetries)->min('failed_attempt.next_attempt_at');

        return new BacklogSnapshot(
            overdue: WebhookDelivery::query()->overdue($now)->count(),
            oldestOverdueSeconds: $this->ageOf($oldestOverdue, $now),
            scheduled: WebhookDelivery::query()
                ->where('state', DeliveryState::Pending->value)
                ->where('next_attempt_at', '>', $now)
                ->count(),
            succeededLast24h: $this->countSince(DeliveryState::Succeeded, $since),
            exhaustedLast24h: $this->countSince(DeliveryState::Exhausted, $since),
            failedLast24h: $this->countSince(DeliveryState::Failed, $since),
            disabledEndpoints: WebhookEndpoint::query()->whereNotNull('disabled_at')->count(),
            unfannedEvents: DB::table('outbox_events')->whereNull('fanned_out_at')->count(),
            oldestUnfannedSeconds: $this->ageOf($oldestUnfanned, $now),
            orphanedRetries: (clone $orphanedRetries)->count(),
            oldestOrphanedRetrySeconds: $this->ageOf($oldestOrphanedRetry, $now),
        );
    }

    private function ageOf(mixed $timestamp, CarbonImmutable $now): ?int
    {
        if ($timestamp === null) {
            return null;
        }

        return max(0, $now->getTimestamp() - CarbonImmutable::parse((string) $timestamp)->getTimestamp());
    }

    private function countSince(DeliveryState $state, CarbonImmutable $since): int
    {
        return WebhookDelivery::query()
            ->where('state', $state->value)
            ->where('attempted_at', '>=', $since)
            ->count();
    }
}

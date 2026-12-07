<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Webhooks;

/**
 * What the outbox looks like right now, for the health probe and the backlog
 * command, which must not disagree with each other.
 */
final readonly class BacklogSnapshot
{
    public function __construct(
        /** Attempts that are due and have not run: the real backlog. */
        public int $overdue,
        /** Age in seconds of the oldest overdue attempt, or null if there is none. */
        public ?int $oldestOverdueSeconds,
        /** Retries waiting for a future time. Not a backlog; the schedule working. */
        public int $scheduled,
        public int $succeededLast24h,
        public int $exhaustedLast24h,
        public int $failedLast24h,
        public int $disabledEndpoints,
        /**
         * Events with no attempts written yet (`fanned_out_at` null). A few seconds of this is
         * the fast path at work; minutes of it is a lost fan-out the relay has not recovered.
         * Counted here because an event that never fanned out has no delivery row, so the
         * overdue count above can never see it.
         */
        public int $unfannedEvents = 0,
        /** Age in seconds of the oldest such event, or null if there is none. */
        public ?int $oldestUnfannedSeconds = null,
        /** Failed attempts that promise a retry that was never written. */
        public int $orphanedRetries = 0,
        /** Seconds since the oldest such retry fell due, or null if there is none. */
        public ?int $oldestOrphanedRetrySeconds = null,
    ) {}

    /**
     * The oldest piece of work that should have happened and has not, whichever kind it is.
     */
    public function oldestBacklogSeconds(): ?int
    {
        $ages = array_filter(
            [$this->oldestOverdueSeconds, $this->oldestUnfannedSeconds, $this->oldestOrphanedRetrySeconds],
            static fn (?int $age): bool => $age !== null,
        );

        return $ages === [] ? null : max($ages);
    }
}

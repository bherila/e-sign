<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Relay;

/**
 * What one relay pass did. Every count is of rows this pass acted on; a row another relay
 * claimed first is not counted.
 */
final readonly class RelayReport
{
    public function __construct(
        public int $eventsFannedOut,
        public int $mailIntentsScheduled,
        public int $retriesWritten,
        public int $deliveriesRedispatched,
        public int $mailRedispatched,
        /** Rows whose step threw. Each was reported; the rest of the pass carried on. */
        public int $failures,
    ) {}

    public function isEmpty(): bool
    {
        return $this->eventsFannedOut === 0
            && $this->mailIntentsScheduled === 0
            && $this->retriesWritten === 0
            && $this->deliveriesRedispatched === 0
            && $this->mailRedispatched === 0
            && $this->failures === 0;
    }
}

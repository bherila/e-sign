<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Relay;

use Carbon\CarbonImmutable;

/**
 * How long a queued job is presumed alive before the relay treats its row as stranded.
 *
 * One number for every path, read from configuration at the moment it is needed rather than
 * captured by a singleton, so the fast path that stamps a lease and the relay that reads it
 * can never disagree about its length.
 *
 * It is a floor on the wait, not a timeout: nothing is cancelled when it runs out. A job that
 * is merely slow and a relay that dispatches the same row again are both safe, because every
 * send is preceded by a claim on the row (see {@see DeliveryRelay}). What the lease buys is
 * that a healthy queue is never second-guessed.
 */
final class RelayLease
{
    /** Never shorter than this, whatever is configured: a minute is one scheduler tick. */
    private const MINIMUM_SECONDS = 60;

    public static function seconds(): int
    {
        return max(self::MINIMUM_SECONDS, (int) config('esign.delivery.relay.lease_seconds', 300));
    }

    public static function from(CarbonImmutable $moment): CarbonImmutable
    {
        return $moment->addSeconds(self::seconds());
    }

    /** Anything stamped at or before this moment has had its full lease. */
    public static function cutoff(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subSeconds(self::seconds());
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Integration\Observability;

use App\Http\Middleware\Api\ApiIdempotency;

/**
 * What the `Idempotency-Key` layer ({@see ApiIdempotency}) did with one write, as a log line
 * reports it. Never the key itself, which a client chooses and may fill with anything.
 *
 * - `none`: the write carried no key and ran.
 * - `first`: the key was new; this request claimed it and ran.
 * - `replayed`: the key and the request matched an earlier one; its stored response was returned
 *   and nothing ran.
 * - `refused`: the key could not be used (reused with a different request, still in flight, or
 *   too long) and the request was refused without running.
 *
 * A log line's `idempotency` is null when the layer was not reached: a read, or a write refused
 * before it (authentication, scope, a limit).
 */
enum IdempotencyOutcome: string
{
    case None = 'none';
    case First = 'first';
    case Replayed = 'replayed';
    case Refused = 'refused';
}

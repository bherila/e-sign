<?php

declare(strict_types=1);

namespace App\Domain\Integration\Observability;

use App\Domain\Integration\Mcp\RestToolCaller;
use App\Http\Middleware\Api\AssignRequestId;
use Illuminate\Support\Str;

/**
 * What ties the log lines of one API request together: its request id, and what the idempotency
 * layer did with the write it made.
 *
 * Registered as a scoped binding, so it is shared by an MCP request and the in-process REST
 * requests its tools make ({@see RestToolCaller}): the MCP line and the REST line of one tool call
 * carry the same `request_id`, and the MCP line can report the idempotency outcome the REST
 * request reached.
 *
 * The request id is assigned by {@see AssignRequestId} on the outermost request and kept for
 * every request nested inside it. It is always generated here, a ULID: an `X-Request-Id` a client
 * sends is not used, because a client could put anything in it, an email address included, and
 * it would be copied into every line.
 */
final class RequestCorrelation
{
    public const HEADER = 'X-Request-Id';

    private ?string $requestId = null;

    private int $depth = 0;

    private ?IdempotencyOutcome $idempotency = null;

    /**
     * A request enters the API. The outermost one gets a new id and a clean slate; one nested
     * inside it (an MCP tool's in-process REST call) keeps the outer request's id.
     */
    public function enter(): string
    {
        if ($this->depth === 0) {
            $this->requestId = (string) Str::ulid();
            $this->idempotency = null;
        }

        $this->depth++;

        return $this->requestId();
    }

    public function leave(): void
    {
        $this->depth = max(0, $this->depth - 1);
    }

    /** Whether the current request runs inside another: an MCP tool's in-process REST call. */
    public function isNested(): bool
    {
        return $this->depth > 1;
    }

    /** The current request's id; outside any request (a queue job, a command), one of its own. */
    public function requestId(): string
    {
        return $this->requestId ??= (string) Str::ulid();
    }

    /** Recorded by the idempotency layer for a write it handled. */
    public function recordIdempotency(IdempotencyOutcome $outcome): void
    {
        $this->idempotency = $outcome;
    }

    /** Forget the last outcome, before a tool call that may or may not reach the layer. */
    public function forgetIdempotency(): void
    {
        $this->idempotency = null;
    }

    public function idempotency(): ?IdempotencyOutcome
    {
        return $this->idempotency;
    }
}

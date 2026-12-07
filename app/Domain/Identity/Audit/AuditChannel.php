<?php

declare(strict_types=1);

namespace App\Domain\Identity\Audit;

use Closure;

/**
 * Which front door an audited action came through, when that is something other than the one
 * its actor implies.
 *
 * A service credential's actions are audited with the credential as the actor, whether an
 * integration called the REST API with it or an agent called an MCP tool, which runs the same
 * REST operation in-process with the same credential (App\Domain\Integration\Mcp\RestToolCaller).
 * The actor is right in both cases; what the trail also needs to say is that an agent did it.
 * While {@see within()} runs, every audit event {@see AuditRecorder} writes carries
 * `via: <channel>` in its payload.
 *
 * Set only by server code around a call it makes itself, never from anything a client sends,
 * so a REST caller cannot claim to be an agent and an agent cannot shed the marker. Bound as a
 * scoped instance, so it cannot outlive the request that set it.
 */
final class AuditChannel
{
    public const MCP = 'mcp';

    private ?string $current = null;

    public function current(): ?string
    {
        return $this->current;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function within(string $channel, Closure $callback): mixed
    {
        $previous = $this->current;
        $this->current = $channel;

        try {
            return $callback();
        } finally {
            $this->current = $previous;
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Identity\OAuth\AgentGrant;
use Closure;
use Illuminate\Http\Request;

/**
 * The OAuth grant an MCP tool call runs its REST operation under.
 *
 * A tool runs the native REST operation in-process, with the caller's own `Authorization`
 * header ({@see RestToolCaller}). A service credential authenticates there exactly as it did
 * at the MCP endpoint. An OAuth token cannot: it is bound to the MCP resource, and the REST
 * routes accept only tokens bound to the REST resource — which is the point of the two
 * audiences. So while the MCP endpoint dispatches a tool for an agent it has already
 * authenticated, this holds that agent's grant, and App\Http\Middleware\AuthenticateApiCaller
 * reuses it for the in-process request that presents the very same token instead of asking
 * Passport again.
 *
 * Nothing a client sends can set it: only {@see McpServerFactory} does, around a dispatch it
 * makes itself, and it is scoped to the request, so it cannot outlive the MCP call. A REST
 * request from outside, with the same MCP token, never finds it set and is refused.
 */
final class ToolCallGrant
{
    private ?AgentGrant $grant = null;

    private ?string $token = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function within(AgentGrant $grant, string $token, Closure $callback): mixed
    {
        [$previousGrant, $previousToken] = [$this->grant, $this->token];
        [$this->grant, $this->token] = [$grant, $token];

        try {
            return $callback();
        } finally {
            [$this->grant, $this->token] = [$previousGrant, $previousToken];
        }
    }

    /** The grant, when this request is the in-process call for the token it presents. */
    public function for(Request $request): ?AgentGrant
    {
        $presented = $request->bearerToken();

        if ($this->grant === null || $this->token === null || ! is_string($presented) || $presented === '') {
            return null;
        }

        return hash_equals($this->token, $presented) ? $this->grant : null;
    }
}

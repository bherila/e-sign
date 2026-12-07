<?php

declare(strict_types=1);

namespace App\Http\Middleware\Api;

use App\Domain\Identity\OAuth\AgentGrant;
use App\Domain\Integration\Mcp\ObservedToolHandler;
use App\Domain\Integration\Observability\IdempotencyOutcome;
use App\Domain\Integration\Observability\RequestCorrelation;
use App\Http\Middleware\AuthenticateApiCaller;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * One structured log line for every REST request an agent holding a person's OAuth token makes
 * (docs/api/native-v1.md, "Observability"), `API agent request` at `info`:
 *
 *     API agent request {"method":"POST","route":"/api/v1/envelopes/{envelope}/send","status":200,
 *                        "duration_ms":31.4,"via":"rest","request_id":"01J…","caller_kind":"oauth",
 *                        "workspace_id":7,"oauth_client_id":"…","person_ref":"prs_…",
 *                        "connection_id":"01J…","token_ref":"tok_…","idempotency":"first"}
 *
 * `via` is `rest` for a request from outside and `mcp` for an MCP tool's in-process call, which
 * carries the MCP request's `request_id` (and so matches that tool call's `MCP tool call` line).
 * `idempotency` is what the idempotency layer did with a write ({@see IdempotencyOutcome}), null
 * when it was not reached. The grant is named as {@see AgentGrant::logContext()} names it.
 *
 * Identifiers only, by construction: the route is its template (`/api/v1/envelopes/{envelope}`),
 * so no id from the path, nothing from the query or the body, no header and no token is read into
 * it. A request whose token was refused writes AuthenticateApiCaller's warning instead; a service
 * credential's requests are not logged here, and the MCP endpoint's own requests are logged per
 * tool call ({@see ObservedToolHandler}).
 *
 * Outside ApiErrorBoundary, so `status` is the one the caller got after the boundary rendered any
 * failure, and inside {@see AssignRequestId}.
 */
final readonly class LogAgentRequest
{
    public const MESSAGE = 'API agent request';

    public function __construct(
        private RequestCorrelation $correlation,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);
        $response = $next($request);
        $grant = $request->attributes->get(AuthenticateApiCaller::GRANT_ATTRIBUTE);

        if ($grant instanceof AgentGrant) {
            $this->record($request, $response, $grant, $started);
        }

        return $response;
    }

    private function record(Request $request, Response $response, AgentGrant $grant, int $started): void
    {
        $route = $request->route();
        $outcome = $request->attributes->get(ApiIdempotency::OUTCOME_ATTRIBUTE);

        Log::info(self::MESSAGE, [
            'method' => $request->getMethod(),
            'route' => $route instanceof Route ? '/'.ltrim($route->uri(), '/') : '(unrouted)',
            'status' => $response->getStatusCode(),
            'duration_ms' => round((hrtime(true) - $started) / 1_000_000, 1),
            'via' => $this->correlation->isNested() ? 'mcp' : 'rest',
            'request_id' => $this->correlation->requestId(),
            'caller_kind' => 'oauth',
            'workspace_id' => (int) $grant->workspace->getKey(),
            ...$grant->logContext(),
            'idempotency' => $outcome instanceof IdempotencyOutcome ? $outcome->value : null,
        ]);
    }
}

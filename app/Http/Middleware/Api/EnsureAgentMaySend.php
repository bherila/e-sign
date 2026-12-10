<?php

declare(strict_types=1);

namespace App\Http\Middleware\Api;

use App\Domain\Identity\Credentials\CurrentPrincipal;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Integration\Mcp\AgentSendPolicy;
use App\Domain\Integration\Mcp\McpToolCatalog;
use App\Domain\Integration\Native\ErrorCode;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The REST half of a person's "Agents may send for them" permission (issue #249,
 * App\Domain\Identity\Agents\MemberAgentPermissions): an agent holding a person's OAuth token
 * whose agents may not send is refused the operations that reach a person by email — cancel an
 * envelope, resend an invitation — with `403 agent_send_disabled`, before anything runs, exactly
 * as the MCP endpoint withholds the same operations ({@see AgentSendPolicy}). Sending is the
 * exception (issue #252): it is let through, and the route records a request for a person to
 * approve instead of sending ({@see McpToolCatalog::REQUEST_TAG}).
 *
 * Which routes those are is not listed here: they are the REST bindings of the operations the
 * tool catalog tags as sending ({@see McpToolCatalog::sendOperations()}), so a send operation
 * added there is refused here too. A caller missing the operation's own scope is left to
 * `require-scope`, which answers `insufficient_scope` as it would anyway: the scope is the first
 * thing to ask for, as on the MCP endpoint.
 *
 * Service credentials are untouched: an integration's REST access is what its scopes allow. The
 * compatibility facade accepts only service credentials, so no agent reaches its send routes.
 *
 * Inside authentication and ahead of ApiIdempotency, so a refusal is never stored against an
 * `Idempotency-Key` and a retry once the person allows it runs.
 */
class EnsureAgentMaySend
{
    public function __construct(
        private readonly CurrentPrincipal $principal,
        private readonly McpToolCatalog $catalog,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $grant = $this->principal->agentGrant();

        if ($grant === null || $grant->maySend) {
            return $next($request);
        }

        $operation = $this->sendOperation($request->route()?->getName());

        if ($operation === null || ! $this->holdsScopes($operation)) {
            return $next($request);
        }

        // Sending is asked for rather than refused (issue #252): the route records a send request
        // and answers `202` (App\Domain\Integration\SendRequests\SendRequester::forSend()).
        if (in_array(McpToolCatalog::REQUEST_TAG, $operation->tags, true)) {
            return $next($request);
        }

        return response()->json([
            'message' => 'This connection may not cancel envelopes or resend invitations in this workspace: the agent '
                .'permissions of the person it acts for do not allow it. A person in the workspace does it in the app.',
            'error' => ErrorCode::AgentSendDisabled->value,
        ], ErrorCode::AgentSendDisabled->status());
    }

    private function sendOperation(?string $routeName): ?Operation
    {
        if ($routeName === null) {
            return null;
        }

        foreach ($this->catalog->sendOperations() as $operation) {
            if ($operation->rest?->routeName === $routeName) {
                return $operation;
            }
        }

        return null;
    }

    private function holdsScopes(Operation $operation): bool
    {
        foreach ($operation->requirement->scopes as $scope) {
            $known = Scope::tryFrom($scope);

            if ($known === null || ! $this->principal->hasScope($known)) {
                return false;
            }
        }

        return true;
    }
}

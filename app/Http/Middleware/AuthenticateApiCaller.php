<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Identity\Credentials\AuthFailureThrottle;
use App\Domain\Identity\Credentials\CurrentPrincipal;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Domain\Identity\OAuth\AgentConnection;
use App\Domain\Identity\OAuth\AgentConnections;
use App\Domain\Identity\OAuth\AgentGrant;
use App\Domain\Identity\OAuth\AgentScopeCeiling;
use App\Domain\Integration\Mcp\ToolCallGrant;
use App\Domain\Integration\Observability\RequestCorrelation;
use App\Models\User;
use BWH\Auth\OAuth\Server\OAuthProtectedResource;
use BWH\Auth\OAuth\Server\OAuthResourceIndicator;
use BWH\Auth\OAuth\Server\ProviderIdentityTokens;
use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Client;
use Laravel\Passport\Guards\TokenGuard;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticate a caller of the native API or the MCP endpoint. Alias: `api-caller`.
 *
 * Two kinds of caller, told apart by what they present:
 *
 * - A **service credential** (`esk_…`, raw or as a bearer token), or nothing at all, goes to
 *   {@see AuthenticateServiceCredential}, unchanged: same checks, same answers, same scopes.
 * - Any other **bearer token**, while the OAuth server is on, is a person's OAuth access token
 *   held by an agent (issue #242, docs/api/mcp-v1.md "Connecting with OAuth").
 *
 * An OAuth token is accepted when, on this request:
 *
 *  1. Passport verifies its signature, expiry and revocation, and the auth package verifies
 *     that its audience is this route's own resource (`ExpectOAuthResource`, which must run
 *     first): a token for the MCP endpoint is refused by the REST routes and the reverse;
 *  2. its owner may still hold credentials (an account that cannot sign in cannot use one,
 *     App\Domain\Identity\OAuth\EsignCredentialOwnerPolicy);
 *  3. the workspace recorded on the token's own row when the person consented exists, and the
 *     person is still a member of it. That row is the only source of tenancy — nothing the
 *     client sends, then or now, can name another workspace;
 *  4. the person's agent permissions there still let them connect agents
 *     (App\Domain\Identity\Agents\MemberAgentPermissions). Turning that off revokes their
 *     tokens as well; this check is what holds if anything were missed;
 *  5. the connection generation recorded on the token's row is still its connection's
 *     (App\Domain\Identity\OAuth\AgentConnection): a token from before a disconnect, a
 *     removal or connect turning off is refused even once the person has reconnected, rejoined
 *     or been allowed to connect again, and a token with no generation is refused outright;
 *  6. on a **write** to the REST API (any method but GET, HEAD or OPTIONS, including the
 *     in-process REST call an MCP write tool makes), the identity provider is asked afresh
 *     whether the person, at the generation and recovery epoch the token was stamped with, is
 *     still active ({@see ProviderIdentityTokens::verifyUser()} with `fresh: true`), as the
 *     browser session middleware does for a session's writes. A read relies on Passport's
 *     revocation check in step 1, which the auth package answers from the shared observation
 *     of the provider (fresh for under 60 seconds). Inert unless provider identity enforcement
 *     is on; an unavailable provider is the package's retryable 503
 *     (docs/operations/provider-identity.md).
 *
 * What it may do is the token's scopes that the person's role in that workspace allows today
 * ({@see AgentScopeCeiling}), worked out here on every call, so a role change or a removal
 * applies to the very next request. Whether its agent may send for the person is read here too,
 * on every call (App\Http\Middleware\Api\EnsureAgentMaySend, and the MCP send tools).
 *
 * Failures answer 401 in the same flat shape as a bad service credential (rewritten into the
 * native envelope by ApiErrorBoundary), spend the same per-address failure budget
 * ({@see AuthFailureThrottle}), and, while the OAuth server is on, carry
 * `resource_metadata` naming this route's own resource (RFC 9728), whichever kind of caller
 * failed, so a client can discover how to connect from its first refused request.
 *
 * The grant it binds is also on the request's attributes ({@see self::GRANT_ATTRIBUTE}), where
 * App\Http\Middleware\Api\LogAgentRequest finds it to log the request.
 */
class AuthenticateApiCaller
{
    /** The verified {@see AgentGrant}, for an OAuth caller. */
    public const GRANT_ATTRIBUTE = 'agent_grant';

    public function __construct(
        private readonly AuthenticateServiceCredential $serviceCredentials,
        private readonly CurrentPrincipal $principal,
        private readonly AuthFailureThrottle $failures,
        private readonly AuthFactory $auth,
        private readonly ToolCallGrant $toolCall,
        private readonly AgentConnections $connections,
        private readonly ProviderIdentityTokens $providerTokens,
        private readonly RequestCorrelation $correlation,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->presentsOAuthToken($request)) {
            // Only a 401 is touched: the service-credential refusal, now also naming where a
            // person's client finds this resource's OAuth metadata.
            return $this->withResourceMetadata($this->serviceCredentials->handle($request, $next));
        }

        $tooMany = $this->failures->refusal($request);

        if ($tooMany !== null) {
            return $tooMany;
        }

        // The MCP endpoint running a tool's REST operation for an agent it already
        // authenticated ({@see ToolCallGrant}).
        $grant = $this->toolCall->for($request);

        if ($grant === null) {
            $grant = $this->verify($request);

            if (! $grant instanceof AgentGrant) {
                return $this->deny($request, $grant);
            }

            // The Connected agents page's "last used" (throttled; the in-process call a tool
            // makes above is the same use, not another).
            $this->connections->recordUse($grant);
        }

        if ($this->isRestWrite($request) && ! $this->providerTokens->verifyUser($grant->person, $grant->tokenId, fresh: true)) {
            return $this->deny($request, 'provider_identity_ended');
        }

        $request->attributes->set(self::GRANT_ATTRIBUTE, $grant);
        $this->principal->bindAgentGrant($grant);

        return $next($request);
    }

    /**
     * A bearer token that is not a service credential, while the OAuth server is on. Off, such
     * a token goes to the service-credential check and is refused there like any other
     * unrecognised secret.
     */
    private function presentsOAuthToken(Request $request): bool
    {
        if (! $this->oauthServerEnabled()) {
            return false;
        }

        $header = trim((string) $request->header('Authorization', ''));

        return preg_match('/^Bearer\s+(\S+)$/iD', $header, $matches) === 1
            && ! str_starts_with($matches[1], 'esk_');
    }

    /**
     * A write to the REST API, while provider identity enforcement is on: what must not wait out
     * the provider observation's freshness window.
     *
     * The MCP endpoint itself is not one: every MCP message is a POST, reads included. Its write
     * tools run their REST operation in-process (App\Domain\Integration\Mcp\RestToolCaller),
     * and that request, under the REST resource with the operation's own method, is checked here.
     */
    private function isRestWrite(Request $request): bool
    {
        return ProviderIdentityTokens::enabled()
            && ! $request->isMethodSafe()
            && OAuthResourceIndicator::nameFor(OAuthResourceIndicator::expectedFor($request)) === 'rest';
    }

    /** The grant, or the reason it was refused (logged, never returned). */
    private function verify(Request $request): AgentGrant|string
    {
        $resource = OAuthResourceIndicator::nameFor(OAuthResourceIndicator::expectedFor($request));

        if ($resource === null) {
            // A route serving OAuth callers without ExpectOAuthResource ahead of this. Fail
            // closed rather than accept a token for any audience.
            return 'route_has_no_resource';
        }

        $guard = $this->auth->guard('api');
        $user = $guard->user();

        if (! $user instanceof User) {
            return 'token_rejected';
        }

        $token = $user->token();

        if (! $token instanceof AccessToken || ! is_string($token->oauth_access_token_id ?? null)) {
            return 'token_rejected';
        }

        if ($user->isDisabled()) {
            return 'owner_refused';
        }

        $row = Passport::token()->newQuery()->whereKey($token->oauth_access_token_id)->first();
        $workspaceId = $row?->getAttribute('workspace_id');

        if ($workspaceId === null) {
            return 'token_has_no_workspace';
        }

        $workspace = Workspace::query()->whereKey($workspaceId)->first();

        if (! $workspace instanceof Workspace) {
            return 'workspace_unavailable';
        }

        $membership = $workspace->membershipFor($user);

        if (! $membership instanceof WorkspaceMembership) {
            return 'not_a_member';
        }

        $permissions = $membership->agentPermissions();

        if (! $permissions->mayConnect()) {
            return 'agent_connect_disabled';
        }

        $client = $guard instanceof TokenGuard ? $guard->client() : null;

        if (! $client instanceof Client) {
            return 'client_unavailable';
        }

        $connection = AgentConnection::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $user->getKey())
            ->where('client_id', (string) $client->getKey())
            ->first(['public_id', 'generation']);
        $generation = $row?->getAttribute('agent_connection_generation');

        if (! $connection instanceof AgentConnection || ! is_numeric($generation) || $connection->generation !== (int) $generation) {
            return 'connection_ended';
        }

        $scopes = $token->oauth_scopes ?? [];

        return new AgentGrant(
            person: $user,
            workspace: $workspace,
            role: $membership->role,
            clientId: (string) $client->getKey(),
            clientName: (string) $client->name,
            tokenId: $token->oauth_access_token_id,
            resource: $resource,
            scopes: AgentScopeCeiling::effective(is_array($scopes) ? $scopes : [], $membership->role),
            maySend: $permissions->maySend(),
            connectionId: $connection->public_id,
        );
    }

    private function deny(Request $request, string $reason): JsonResponse
    {
        $this->failures->recordFailure($request);

        // The token is not in this array and must never be added to it.
        Log::warning('OAuth access token authentication failed.', [
            'reason' => $reason,
            'request_id' => $this->correlation->requestId(),
            'ip' => $request->ip(),
            'method' => $request->method(),
            'path' => '/'.ltrim($request->path(), '/'),
        ]);

        $response = response()->json([
            'message' => 'Invalid or expired OAuth access token.',
            'error' => 'invalid_credential',
        ], Response::HTTP_UNAUTHORIZED, [
            'WWW-Authenticate' => 'Bearer realm="esign", error="invalid_token"',
            'Cache-Control' => 'private, no-store',
        ]);

        return $this->withResourceMetadata($response);
    }

    /**
     * Name this route's protected-resource metadata in a 401's challenge, so an OAuth client
     * refused here learns where to connect (RFC 9728 section 5.1). Only while the OAuth server
     * is on: off, the documents it would point at are not served.
     *
     * @template T of Response
     *
     * @param  T  $response
     * @return T
     */
    private function withResourceMetadata(Response $response): Response
    {
        if ($response->getStatusCode() !== Response::HTTP_UNAUTHORIZED || ! $this->oauthServerEnabled()) {
            return $response;
        }

        $url = OAuthProtectedResource::metadataUrl();
        $challenge = (string) $response->headers->get('WWW-Authenticate', 'Bearer realm="esign"');

        if ($url !== null && ! str_contains($challenge, 'resource_metadata=')) {
            $response->headers->set('WWW-Authenticate', $challenge.', resource_metadata="'.addcslashes($url, '\\"').'"');
        }

        return $response;
    }

    private function oauthServerEnabled(): bool
    {
        return (bool) config('bherila-auth.oauth_server.enabled', false);
    }
}

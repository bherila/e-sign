<?php

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\OAuth\AgentConnections;
use App\Domain\Identity\OAuth\OAuthWorkspaceBinding;
use App\Http\Middleware\OAuth\PrepareAgentAuthorization;
use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport's consent approval (`POST /oauth/authorize`), capturing the connection generation the
 * grant is issued under (issue #279, docs/operations/agent-oauth.md "Generations").
 *
 * Passport's own step runs first and unchanged: it checks the one-time `auth_token` against the
 * session and takes the authorization request the server kept there, so the client, redirect,
 * scopes and PKCE challenge are the validated request's, never anything submitted with the
 * approval. Then, at that trusted boundary, the person is checked to be the one the request is
 * for, the workspace chosen on the form (App\Http\Middleware\OAuth\PrepareAgentAuthorization) is
 * checked again under the membership and connection locks, and the connection's current
 * generation is captured ({@see AgentConnections::captureConsent()}). The code issued next
 * carries that generation, and is refused if the connection is ended in between.
 */
class AgentApproveAuthorizationController extends ApproveAuthorizationController
{
    protected function getAuthRequestFromSession(Request $request): AuthorizationRequestInterface
    {
        $authRequest = parent::getAuthRequestFromSession($request);
        $person = $request->user();
        $binding = app(OAuthWorkspaceBinding::class);

        abort_unless(
            $person instanceof User && (string) $authRequest->getUser()?->getIdentifier() === (string) $person->getKey(),
            Response::HTTP_FORBIDDEN,
            'This authorization request is not yours.',
        );

        $workspace = Workspace::query()->whereKey($binding->workspaceIdOrFail())->first();
        $clientId = (string) $authRequest->getClient()->getIdentifier();

        abort_unless($workspace instanceof Workspace, Response::HTTP_FORBIDDEN, PrepareAgentAuthorization::MAY_NOT_CONNECT_HERE);

        try {
            $generation = app(AgentConnections::class)->captureConsent($workspace, $person, $clientId);
        } catch (OAuthServerException) {
            abort(Response::HTTP_FORBIDDEN, PrepareAgentAuthorization::MAY_NOT_CONNECT_HERE);
        }

        $binding->bind($workspace, $person->getKey(), $clientId, $generation);

        return $authRequest;
    }
}

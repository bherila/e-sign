<?php

declare(strict_types=1);

namespace App\Http\Middleware\OAuth;

use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\OAuth\AgentWorkspaceChoices;
use App\Domain\Identity\OAuth\OAuthWorkspaceBinding;
use App\Models\User;
use BWH\Auth\OAuth\Credentials\CredentialOwnerPolicy;
use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

/**
 * e-sign's part of the consent screen (issue #242), on Passport's authorization routes.
 *
 * Showing it (`GET /oauth/authorize`), for a signed-in person:
 *
 * - refuses a person who may not hold OAuth credentials, who belongs to no workspace and so
 *   has nothing to connect an agent to, or whose agent permissions let them connect agents to
 *   none of their workspaces (App\Domain\Identity\Agents\MemberAgentPermissions);
 * - lets the page's form submission end at the client's registered redirect URI, which the
 *   application's Content Security Policy would otherwise block (`form-action` covers the
 *   redirect a form submission follows): the origin is admitted on this one page, and only
 *   when it is one of the client's own registered redirect URIs.
 *
 * Approving it (`POST /oauth/authorize`) binds the grant to the workspace the person picked
 * (`workspace`, a workspace public id). It must be one they are a member of and may connect
 * agents to; a person with exactly one workspace may leave it out. The choice goes into {@see OAuthWorkspaceBinding},
 * from which the authorization code records it — the only time a workspace is ever chosen for
 * an agent. It is a preliminary choice: once Passport has validated the approval against the
 * session, App\Http\Controllers\OAuth\AgentApproveAuthorizationController checks it again for the
 * validated request's own person and client, under the membership and connection locks, and
 * captures the connection generation the grant is issued under. Denying (`DELETE`) needs no
 * workspace.
 */
final class PrepareAgentAuthorization
{
    /** The extra `form-action` source for the consent page (App\Http\Csp\ApplicationPolicy). */
    public const FORM_ACTION_ATTRIBUTE = 'esign.oauth.form_action';

    public const MAY_NOT_CONNECT_ANYWHERE = 'You may not connect agents to any of your workspaces. An owner or administrator '
        .'decides who may, and you may have turned it off for yourself on a workspace\'s Connected agents page.';

    public const MAY_NOT_CONNECT_HERE = 'You may not connect agents to that workspace. An owner or administrator decides '
        .'who may, and you may have turned it off for yourself on its Connected agents page.';

    public function __construct(
        private readonly AuthFactory $auth,
        private readonly CredentialOwnerPolicy $owners,
        private readonly AgentWorkspaceChoices $choices,
        private readonly OAuthWorkspaceBinding $binding,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $showing = $request->routeIs('passport.authorizations.authorize');
        $approving = $request->routeIs('passport.authorizations.approve');

        if (! $showing && ! $approving) {
            return $next($request);
        }

        $person = $this->auth->guard((string) config('passport.guard', 'web'))->user();

        if (! $person instanceof User) {
            // Passport sends a guest to sign in and back.
            return $next($request);
        }

        abort_unless($this->owners->mayHoldCredentials($person), Response::HTTP_FORBIDDEN, 'This account cannot connect agents.');

        if ($showing) {
            abort_if(
                $this->choices->for($person) === [],
                Response::HTTP_FORBIDDEN,
                'You are not a member of any workspace, so there is nothing to connect an agent to.',
            );

            abort_unless(
                $this->choices->mayConnectAny($person),
                Response::HTTP_FORBIDDEN,
                self::MAY_NOT_CONNECT_ANYWHERE,
            );

            $this->admitRedirectOrigin($request);

            return $next($request);
        }

        $this->binding->set($this->chosenWorkspace($request, $person));

        return $next($request);
    }

    private function chosenWorkspace(Request $request, User $person): Workspace
    {
        $chosen = $request->input('workspace');

        if ($chosen === null || $chosen === '') {
            $sole = $this->choices->sole($person);

            abort_unless($sole instanceof Workspace, Response::HTTP_UNPROCESSABLE_ENTITY, 'Choose the workspace this agent may act in.');

            return $this->connectable($person, $sole);
        }

        $workspace = is_string($chosen) ? $this->choices->find($person, $chosen) : null;

        abort_unless($workspace instanceof Workspace, Response::HTTP_FORBIDDEN, 'You are not a member of that workspace.');

        return $this->connectable($person, $workspace);
    }

    private function connectable(User $person, Workspace $workspace): Workspace
    {
        abort_unless($this->choices->mayConnect($person, $workspace), Response::HTTP_FORBIDDEN, self::MAY_NOT_CONNECT_HERE);

        return $workspace;
    }

    /**
     * Admit the redirect URI's origin to this page's `form-action`, when the client registered
     * that exact URI. Passport validates it again before redirecting; this only decides what
     * the browser may follow.
     */
    private function admitRedirectOrigin(Request $request): void
    {
        $clientId = $request->query('client_id');
        $redirectUri = $request->query('redirect_uri');

        if (! is_string($clientId) || ! is_string($redirectUri) || $clientId === '' || $redirectUri === '') {
            return;
        }

        $client = Passport::client()->newQuery()->whereKey($clientId)->first();

        if (! $client instanceof Client || ! in_array($redirectUri, $client->redirect_uris ?? [], true)) {
            return;
        }

        $source = self::sourceFor($redirectUri);

        if ($source !== null) {
            $request->attributes->set(self::FORM_ACTION_ATTRIBUTE, $source);
        }
    }

    /**
     * The CSP source expression for a redirect URI: the origin of an http(s) URI, or the bare
     * scheme of a native app's private-use URI (RFC 8252 section 7.1). Anything that could
     * carry a character with meaning in the header is refused, not escaped.
     */
    public static function sourceFor(string $redirectUri): ?string
    {
        $parts = parse_url($redirectUri);

        if (! is_array($parts) || ! isset($parts['scheme'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if (preg_match('/\A[a-z][a-z0-9+.-]*\z/', $scheme) !== 1
            || in_array($scheme, ['javascript', 'data', 'blob', 'filesystem', 'vbscript', 'file'], true)) {
            return null;
        }

        if (! in_array($scheme, ['http', 'https'], true)) {
            return $scheme.':';
        }

        $host = strtolower($parts['host'] ?? '');

        if (preg_match('/\A(\[[0-9a-f:.]+\]|[a-z0-9.-]+)\z/', $host) !== 1) {
            return null;
        }

        return $scheme.'://'.$host.(isset($parts['port']) ? ':'.(int) $parts['port'] : '');
    }
}

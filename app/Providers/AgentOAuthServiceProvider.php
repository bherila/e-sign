<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\OAuth\EsignCredentialOwnerPolicy;
use App\Domain\Identity\OAuth\OAuthWorkspaceBinding;
use App\Domain\Identity\OAuth\WorkspaceBoundAccessTokenRepository;
use App\Domain\Identity\OAuth\WorkspaceBoundAuthCodeRepository;
use App\Domain\Identity\OAuth\WorkspaceBoundRefreshTokenRepository;
use App\Domain\Integration\Mcp\ToolCallGrant;
use App\Http\Controllers\OAuth\AgentAuthorizationController;
use BWH\Auth\OAuth\Credentials\CredentialOwnerPolicy;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Passport;

/**
 * The agent authorization server (issue #242, docs/api/mcp-v1.md "Connecting with OAuth").
 *
 * bherila/auth-laravel's agent preset (`bherila-auth.oauth_server`) runs the OAuth protocol;
 * this provider adds what is e-sign's own: every credential is bound to the one workspace the
 * person chose, the consent screen asks for that workspace every time, and only a person who
 * can still sign in may hold a credential.
 */
class AgentOAuthServiceProvider extends ServiceProvider
{
    /** Access tokens are short-lived; a client renews them with its refresh token. */
    public const ACCESS_TOKEN_MINUTES = 15;

    /** How long a connection lasts without being used before the person must consent again. */
    public const REFRESH_TOKEN_DAYS = 30;

    /** Passport's routes that read the signed-in person from the web session. */
    private const SESSION_ROUTES = [
        'passport.authorizations.authorize',
        'passport.authorizations.approve',
        'passport.authorizations.deny',
        'passport.token.refresh',
    ];

    public function register(): void
    {
        // Every grant here is authorization code with PKCE from a browser-capable client. The
        // device grant would only add an unauthenticated endpoint nothing uses.
        Passport::$deviceCodeGrantEnabled = false;

        $this->app->scoped(OAuthWorkspaceBinding::class);
        $this->app->scoped(ToolCallGrant::class);

        $this->app->bind(CredentialOwnerPolicy::class, EsignCredentialOwnerPolicy::class);
        $this->app->bind(AuthorizationController::class, AgentAuthorizationController::class);
        // Passport hands its controller the session guard contextually; the subclass needs the
        // same guard, or it could not be built.
        $this->app->when(AgentAuthorizationController::class)
            ->needs(StatefulGuard::class)
            ->give(static fn (): StatefulGuard => Auth::guard(config('passport.guard')));

        // After the auth package's own bindings (package providers register first), which these
        // extend: the package keeps every resource and owner check, and these add the
        // workspace. Codes and refresh tokens are only the package's while the server is on.
        $this->app->bind(AccessTokenRepository::class, WorkspaceBoundAccessTokenRepository::class);

        if ((bool) config('bherila-auth.oauth_server.enabled', false)) {
            $this->app->bind(AuthCodeRepository::class, WorkspaceBoundAuthCodeRepository::class);
            $this->app->bind(RefreshTokenRepository::class, WorkspaceBoundRefreshTokenRepository::class);
        }
    }

    public function boot(): void
    {
        // Explicitly, rather than relying on the preset: it registers the catalog only while
        // Passport has none, and Passport's scopes are static.
        Passport::tokensCan(Scope::oauthCatalog());
        Passport::authorizationView('oauth.authorize');
        Passport::tokensExpireIn(now()->addMinutes(self::ACCESS_TOKEN_MINUTES));
        Passport::refreshTokensExpireIn(now()->addDays(self::REFRESH_TOKEN_DAYS));

        // Passport's session routes act as the signed-in person, so they check the provider
        // session like every other `auth` route (tests/Feature/Auth/ProviderSessionRouteCensusTest).
        // Consenting is acting as that person too, so the consent page is checked as well.
        $this->app->booted(static function (): void {
            foreach (self::SESSION_ROUTES as $name) {
                Route::getRoutes()->getByName($name)?->middleware('provider-session');
            }
        });
    }
}

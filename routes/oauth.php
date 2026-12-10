<?php

use App\Http\Controllers\OAuth\AgentApproveAuthorizationController;
use App\Http\Controllers\OAuth\AgentAuthorizationController;
use App\Http\Middleware\OAuth\PrepareAgentAuthorization;
use BWH\Auth\OAuth\Server\AgentOAuthServer;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

/*
|--------------------------------------------------------------------------
| The agent authorization server (issue #242)
|--------------------------------------------------------------------------
|
| Discovery and dynamic client registration, from bherila/auth-laravel's agent preset:
|
|   GET  /.well-known/oauth-authorization-server              RFC 8414 metadata
|   GET  /.well-known/oauth-protected-resource/api/v1         RFC 9728, the REST API
|   GET  /.well-known/oauth-protected-resource/api/v1/mcp     RFC 9728, the MCP endpoint
|   POST /oauth/register                                      RFC 7591, public clients only,
|                                                             throttled to 10 an hour per address
|
| Outside the `web` group (no session, no CSRF: machines call these).
|
| Then the authorization and token endpoints, Passport's own controllers under Passport's own
| route names. They are declared here rather than by Passport (AgentOAuthServiceProvider calls
| Passport::ignoreRoutes()) for one reason: e-sign's consent step has to run *after* the session
| has started and the person is known, and only route middleware declared on the route itself
| does that, cached routes included. Passport's `passport.middleware` group wraps its `web`
| routes from outside, so anything in it runs before the session exists. The preset's own
| middleware (kill switch, PKCE, resource binding) still wraps every route here, as it would
| have wrapped Passport's. Only the grants the preset uses are served: no device grant, no
| transient-token refresh, no JSON management API.
|
| Every route in this file is a 404 where no signing keys are configured (config/bherila-auth.php).
|
| docs/api/mcp-v1.md "With OAuth, as a person" walks a client through them.
|
*/

AgentOAuthServer::routes();

Route::prefix('oauth')
    ->name('passport.')
    ->middleware(AgentOAuthServer::passportMiddleware())
    ->group(static function (): void {
        Route::post('/token', [AccessTokenController::class, 'issueToken'])
            ->middleware('throttle')
            ->name('token');

        // The consent screen, and the person's answer to it. `provider-session` because
        // consenting acts as the signed-in person (tests/Feature/Auth/ProviderSessionRouteCensusTest);
        // PrepareAgentAuthorization last, once both the session and the person are known.
        Route::get('/authorize', [AgentAuthorizationController::class, 'authorize'])
            ->middleware(['web', 'provider-session', PrepareAgentAuthorization::class])
            ->name('authorizations.authorize');

        Route::middleware(['web', 'auth:'.config('passport.guard', 'web'), 'provider-session'])->group(static function (): void {
            // Passport's approval, which then captures the connection generation the grant is
            // issued under (AgentApproveAuthorizationController, issue #279).
            Route::post('/authorize', [AgentApproveAuthorizationController::class, 'approve'])
                ->middleware(PrepareAgentAuthorization::class)
                ->name('authorizations.approve');

            Route::delete('/authorize', [DenyAuthorizationController::class, 'deny'])
                ->name('authorizations.deny');
        });
    });

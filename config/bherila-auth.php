<?php

use App\Domain\Identity\Credentials\Scope;
use App\Models\User;
use BWH\Auth\Http\Middleware\RequireActiveProviderSession;
use BWH\Auth\OAuth\Server\AgentOAuthServer;

// The route-family toggles below must track App\Domain\Identity\Enums\AuthMode's decision,
// but this file is `require`d by Illuminate\Foundation\Bootstrap\LoadConfiguration before the
// application container exists and before this very array has been merged into the config
// repository. That rules out calling AuthMode::current() here (it needs
// config('esign.auth_mode'), and "esign.php" sorts after "bherila-auth.php" so it has not
// loaded yet) and rules out OAuthClient::isConfigured() (it reads
// config('bherila-auth.oauth_client.*') — this same array — before it exists in the
// repository). So the auto/sso/local decision is duplicated here directly from env().
// AuthMode::fromSetting() remains the source of truth at request time, including its
// stricter validation: an unrecognised ESIGN_AUTH_MODE throws there, where here it only gates
// route registration and falls back to the 'auto' behaviour instead.
$esignAuthMode = strtolower(trim((string) env('ESIGN_AUTH_MODE', 'auto')));
$oauthClientConfigured = trim((string) env('OAUTH_CLIENT_ID', '')) !== ''
    && trim((string) env('OAUTH_PROVIDER_URL', '')) !== '';
$resolvedSsoMode = match ($esignAuthMode) {
    'local', 'standalone' => false,
    'sso' => true,
    default => $oauthClientConfigured,
};

// ESIGN_LOCAL_AUTH_ROUTES overrides the automatic choice: 'on' always registers the
// standalone-mode route families below, 'off' always drops them, and 'auto' (default)
// follows $resolvedSsoMode.
$localAuthRoutesSetting = strtolower(trim((string) env('ESIGN_LOCAL_AUTH_ROUTES', 'auto')));
$localAuthRoutesEnabled = match ($localAuthRoutesSetting) {
    'on' => true,
    'off' => false,
    default => ! $resolvedSsoMode,
};

return [
    // Package-owned API routes. Password reset, authenticated password change, email
    // two-factor, and passkeys are the standalone mode's supporting flows, and the
    // application owns the pages that call them. Nothing in SSO mode can use a local
    // password — there is no password login route, and the standalone controller refuses
    // any user that has an identity binding — so these route families follow the
    // resolved auth mode automatically: enabled in standalone mode, disabled in SSO mode.
    // Override with ESIGN_LOCAL_AUTH_ROUTES=on|off; default is auto.
    //
    // RequireActiveProviderSession runs on all of them: the ones behind `auth` (passkey
    // management, change and confirm password, the audit-log routes) are session-authenticated
    // person routes, and on the guest ones (forgot/reset password, passkey sign-in, two-factor)
    // it has no signed-in user and passes straight through. A pass-through until provider
    // identity enforcement is on; docs/operations/provider-identity.md.
    'routes' => [
        'enabled' => true,
        'prefix' => 'api',
        'middleware' => ['web', RequireActiveProviderSession::class],
        'passkeys' => $localAuthRoutesEnabled,
        'password_resets' => $localAuthRoutesEnabled,
        'change_password' => $localAuthRoutesEnabled,
        'confirm_password' => $localAuthRoutesEnabled,
        'two_factor' => $localAuthRoutesEnabled,
    ],

    'oauth_client' => [
        // Shared OAuth authorization-code + PKCE client mechanics. Applications still
        // own local user provisioning and authorization policy after identity resolution.
        'provider' => env('OAUTH_PROVIDER', 'bherila'),
        // No fallback hostname: an unconfigured install must resolve to standalone mode
        // (AuthMode::fromSetting()/OAuthClient::isConfigured()), not silently point at
        // whichever provider happened to be this package's original operator.
        'base_url' => env('OAUTH_PROVIDER_URL', ''),
        'client_id' => env('OAUTH_CLIENT_ID'),
        'client_secret' => env('OAUTH_CLIENT_SECRET'),
        // Must match the route this application registers (routes/web.php) and the exact
        // string registered at the provider.
        'redirect_uri' => env('OAUTH_REDIRECT_URI', rtrim((string) env('APP_URL'), '/').'/auth/callback'),
        'scope' => env('OAUTH_SCOPE', 'identity:read'),
        'authorize_path' => '/oauth/authorize',
        'token_path' => '/oauth/token',
        'identity_path' => '/api/oauth/user',
        // Relying-party initiated logout. Ending only the local session leaves the provider
        // still recognising the person, so the next sign-in returns them without a prompt.
        'end_session_path' => '/oauth/end-session',
        'application_launcher_path' => '/applications',
    ],

    'oauth_login' => [
        'redirect_denied_to_provider' => true,
    ],

    // Provider identity (lifecycle) enforcement: a browser session whose identity the provider
    // has since disabled, deleted, reset or ungranted is signed out here, and a sign-in the
    // provider cannot verify is refused. Off by default and inert while off; adoption, cutover
    // and the inventory of what it covers are in docs/operations/provider-identity.md. The
    // package defaults fill in everything not named here.
    'provider_identity' => [
        // Before cutover, the switch. Once `bherila-auth:provider-identity-cutover record` has
        // run, enforcement stays on whatever this says. Application code never reads this key:
        // it asks ProviderIdentityEnforcement::enabled(), which honours the recorded cutover.
        'enabled' => (bool) env('BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED', false),
        'cutover_connection' => env('BHERILA_AUTH_PROVIDER_IDENTITY_CUTOVER_CONNECTION'),
        // One status observation per provider subject, shared by every session of that person.
        // Must be a store every web worker shares. Null uses CACHE_STORE, which every supported
        // deployment sets to `database` (shared by construction); never `array` or a per-host
        // `file` store behind more than one web host.
        'cache_store' => env('BHERILA_AUTH_PROVIDER_IDENTITY_CACHE_STORE'),
        // The binding lives in `identity_bindings`, read by IdentityBindingResolver
        // (app/Domain/Identity/Auth, bound in AppServiceProvider), so the package's `binding`
        // column names are not used.
        //
        // An ended session is sent to the sign-in page, which offers single sign-on again.
        'expired_redirect_route' => 'login',
        // Both modes name their sign-out route `logout` (routes/web.php). It carries no
        // provider-session middleware in any case; listed so it stays reachable if it ever does.
        'except_routes' => ['logout'],
    ],

    // Optional OAuth authorization-server helpers for applications exposing an
    // MCP or other protected API through Laravel Passport. Routes remain owned
    // by the application so this package never enables an authorization server
    // merely by being installed.
    // The agent authorization server (issue #242, docs/api/mcp-v1.md "Connecting with OAuth"):
    // a person connects a chat client or a REST connector to one workspace they belong to, and
    // the client then acts as them, within that workspace and their role there. The preset
    // supplies S256 PKCE, public dynamic client registration, RFC 8707 audiences and the
    // discovery documents; everything below is e-sign's choice.
    //
    // Two protected resources, each its own audience: `rest` is the native API at /api/v1 and
    // `mcp` the MCP endpoint at /api/v1/mcp. A token bound to one is refused at the other.
    // `mcp:use` exists only on `mcp`; the module scopes are on both. A client that names no
    // resource is bound to `mcp`, because the clients that omit it are chat clients connecting
    // to the MCP endpoint. Every scope needs a resource, so no unbound token can carry one.
    //
    // On wherever its signing keys are configured (config/passport.php; where each deployment
    // keeps them is docs/operations/agent-oauth.md), and off, answering nothing, where they are
    // not. There is no installation-wide switch beyond that: who may connect an agent, and what
    // it may do, is each workspace's and each person's setting in the database. Service
    // credentials keep working either way.
    'oauth_server' => AgentOAuthServer::config(Scope::oauthCatalog(), [
        'enabled' => (static fn (): bool => (filled(env('PASSPORT_PRIVATE_KEY')) && filled(env('PASSPORT_PUBLIC_KEY')))
            || (is_file(storage_path('oauth-private.key')) && is_file(storage_path('oauth-public.key'))))(),
        'resources' => [
            'mcp' => [
                'path' => '/api/v1/mcp',
                'scopes' => [Scope::McpUse->value, ...array_map(static fn (Scope $scope): string => $scope->value, Scope::modules())],
            ],
            'rest' => [
                'path' => '/api/v1',
                'scopes' => array_map(static fn (Scope $scope): string => $scope->value, Scope::modules()),
            ],
        ],
        'assume_omitted_resource' => 'mcp',
        // Recorded on every token issued, so the daily prune judges a self-registered client by
        // when it was last used rather than when it registered (docs/operations/agent-oauth.md).
        'dynamic_clients' => ['last_used_at_column' => 'last_used_at'],
        'resource_required_scopes' => array_keys(Scope::oauthCatalog()),
        'consent' => [
            'app_name' => env('APP_NAME', 'BWH eSign'),
            'heading' => 'Connect :client to :app?',
            'intro' => ':client is asking to act as you in one :app workspace.',
            'trust_warning' => 'Only continue if you recognize and trust this application. It can act as you in the workspace you choose until you or an administrator remove it.',
            'dynamic_client_warning' => 'This application registered automatically. After approval, your browser returns to:',
            'policy_notice' => 'Your role in the workspace you choose still limits every request: an agent can never do more there than you can, and losing access to the workspace ends its access too.',
        ],
    ]),

    'oauth_resource_server' => [
        // Backchannel validation for a separately deployed authorization server.
        // Active responses are still checked locally against the exact issuer,
        // resource, audience, and temporal claims before they are trusted.
        'introspection_endpoint' => env('OAUTH_INTROSPECTION_ENDPOINT'),
        'client_id' => env('OAUTH_INTROSPECTION_CLIENT_ID'),
        'client_secret' => env('OAUTH_INTROSPECTION_CLIENT_SECRET'),
        'issuer' => env('OAUTH_RESOURCE_ISSUER'),
        'resource' => env('OAUTH_RESOURCE_URI'),
        'timeout_seconds' => (int) env('OAUTH_INTROSPECTION_TIMEOUT_SECONDS', 5),
    ],

    // Delegated application access (issue #111): the package serves POST /application-access with
    // the adapter bound in AppServiceProvider. The ESIGN_ names are kept so existing deployments and
    // the CI integration job need no change. Every value that decides whom to trust is pinned here;
    // see docs/operations/delegated-access.md.
    'delegated_access' => [
        'enabled' => filter_var(env('ESIGN_DELEGATED_ACCESS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // Updates, provisioning and removals are refused before the adapter until this is on, so
        // reads can be piloted with writes impossible, whatever the provider allows.
        'writes_enabled' => filter_var(env('ESIGN_DELEGATED_ACCESS_WRITES_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        // Must be the sign-in provider's oauth_client.base_url (a trailing slash aside), or every
        // delegated request is refused with invalid_verifier_configuration.
        'issuer' => env('ESIGN_DELEGATED_ACCESS_ISSUER', ''),
        'endpoint' => env('ESIGN_DELEGATED_ACCESS_ENDPOINT', ''),
        'application' => env('ESIGN_DELEGATED_ACCESS_APPLICATION', ''),
        'public_keys' => env('ESIGN_DELEGATED_ACCESS_PUBLIC_KEYS', ''),
        // The raw OAUTH_PROVIDER, with no default: it must be set and match oauth_client.provider.
        'oauth_provider' => env('OAUTH_PROVIDER'),
        'path' => '/application-access',
        'per_minute' => 120,
    ],

    'migrations' => [
        'drop_tables_on_rollback' => false,
    ],

    'audit' => [
        // 'null' discards events; 'database' persists them to the audit table. Enabled here
        // because the login throttle below is backed by the same rows: with a null driver
        // nothing is recorded, so nothing is ever counted and the lockout silently does
        // nothing. Authentication events stay in this table; `esign_audit_events` is the
        // application trail (docs/ARCHITECTURE.md).
        'driver' => env('BHERILA_AUTH_AUDIT_DRIVER', 'database'),
        'table' => 'auth_audit_log',
        // Expose the package's read endpoints (own login history + admin list). Off by default.
        'routes_enabled' => env('BHERILA_AUTH_AUDIT_ROUTES', false),
        // null = retain forever (no pruning). Set a positive integer to enable `model:prune`.
        'retention_days' => env('BHERILA_AUTH_AUDIT_RETENTION_DAYS'),
        // Gate ability required for the cross-user admin endpoint; null disables that route.
        // IMPORTANT: the ability must verify that the user is active/approved AND is an admin.
        // The package enforces its own RequireActiveUser check on top of this gate, but the
        // gate should still verify account state independently so your Gate definition is
        // correct even when called from other locations. Example: check both ->is_admin and
        // ->approved_at, not just the role.
        'admin_ability' => env('BHERILA_AUTH_AUDIT_ADMIN_ABILITY'),
    ],

    'throttle' => [
        // Brute-force lockout backed by auth_audit_log rows, enforced by the standalone
        // password login controller. On by default: a self-hosted installation exposing a
        // password form on the public internet is the normal case, and a lockout that has
        // to be switched on is a lockout most deployments will not have.
        //
        // Applications behind a proxy must configure Laravel's trusted proxies, or every
        // request resolves to the proxy's address and the 'ip' half of the key groups every
        // visitor together.
        'enabled' => env('BHERILA_AUTH_THROTTLE_ENABLED', true),
        'max_attempts' => env('BHERILA_AUTH_THROTTLE_MAX_ATTEMPTS', 5),
        'decay_minutes' => env('BHERILA_AUTH_THROTTLE_DECAY_MINUTES', 15),
        // How failed attempts are grouped into a lockout key:
        //   'email'    — per account: count an email's failures across all source IPs
        //   'ip'       — per source: count an IP's failures across all emails
        //   'email_ip' — per account+source pair (most conservative; default)
        // Any other value falls back to 'email_ip'.
        'key' => env('BHERILA_AUTH_THROTTLE_KEY', 'email_ip'),
        'record_blocked' => env('BHERILA_AUTH_THROTTLE_RECORD_BLOCKED', true),
    ],

    'password_resets' => [
        'reset_url' => env('BHERILA_AUTH_PASSWORD_RESET_URL', env('APP_URL', '').'/reset-password/{token}?email={email}'),
        'request_url' => env('BHERILA_AUTH_PASSWORD_REQUEST_URL', '/forgot-password'),
        'redirect_after_reset' => env('BHERILA_AUTH_PASSWORD_RESET_REDIRECT', '/'),
        'mail_subject' => env('BHERILA_AUTH_PASSWORD_RESET_MAIL_SUBJECT', 'Reset your :app password'),
        'notice_subject' => env('BHERILA_AUTH_PASSWORD_NOTICE_MAIL_SUBJECT', 'Your :app password was changed'),
        'verify_email_on_reset' => false,
    ],

    'two_factor' => [
        'table' => 'auth_two_factor_attempts',
        'expires_minutes' => 15,
        // Fixed-code bypass for automated tests and local development. Off by default,
        // and even when on it applies only to accounts explicitly flagged `is_test`
        // AND only in the environments listed below (an empty list means any).
        // All three conditions must hold, so turning this off really does turn it off.
        'allow_test_code' => env('BHERILA_AUTH_ALLOW_TEST_2FA_CODE', false),
        'test_code_environments' => ['local', 'testing'],
        'test_code' => '999999',
        'mail_subject' => env('BHERILA_AUTH_TWO_FACTOR_MAIL_SUBJECT', 'Verify your login - :app'),
        'login_url' => env('BHERILA_AUTH_LOGIN_URL', '/login'),
        'session_user_key' => 'bherila_auth_2fa_user_id',
        'session_remember_key' => 'bherila_auth_2fa_remember',
    ],

    'passkeys' => [
        'table' => 'auth_passkeys',
        'rp_name' => env('WEBAUTHN_RP_NAME', env('APP_NAME', 'App')),
        // The registrable domain credentials bind to. Set this once per deployment
        // (for example `example.com`) so credentials stay valid across every subdomain
        // rather than being pinned to whichever host served the registration page.
        // Leave unset in local development to derive it from the request host.
        'rp_id' => env('WEBAUTHN_RP_ID'),
        'allowed_origins' => array_filter(array_map('trim', explode(',', env('WEBAUTHN_ALLOWED_ORIGINS', '')))),
        'timeout' => 60000,
        'resident_key' => env('WEBAUTHN_RESIDENT_KEY', 'preferred'),
        'user_verification' => env('WEBAUTHN_USER_VERIFICATION', 'preferred'),
    ],

    'users' => [
        'model' => config('auth.providers.users.model', User::class),
        'name_attribute' => 'name',
        'email_attribute' => 'email',
        'force_change_password_attribute' => null,
    ],
];

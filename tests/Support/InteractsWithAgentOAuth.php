<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use RuntimeException;

/**
 * The agent OAuth flow (issue #242) as a test drives it: a self-registered public client, the
 * consent screen with its workspace picker, and the PKCE code exchange.
 *
 * The server runs wherever its signing keys are configured, which the auth package reads at boot,
 * so this puts a pair in the environment before the application is created, as a deployment does
 * with PASSPORT_PRIVATE_KEY/PASSPORT_PUBLIC_KEY (one line each, newlines written as `\n`). The
 * pair is generated once per process: a 2048-bit RSA pair costs a noticeable fraction of a second.
 */
trait InteractsWithAgentOAuth
{
    protected const AGENT_REDIRECT_URI = 'http://127.0.0.1:3210/callback';

    /** @var array{private: string, public: string}|null */
    private static ?array $agentOAuthKeys = null;

    /** @return array<string, string> */
    protected function bootEnvironment(): array
    {
        if (self::$agentOAuthKeys === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

            if ($key === false || ! openssl_pkey_export($key, $private)) {
                throw new RuntimeException('Could not generate a test RSA key.');
            }

            $details = openssl_pkey_get_details($key);
            self::$agentOAuthKeys = ['private' => (string) $private, 'public' => (string) ($details['key'] ?? '')];
        }

        return [
            ...parent::bootEnvironment(),
            'PASSPORT_PRIVATE_KEY' => str_replace("\n", '\n', self::$agentOAuthKeys['private']),
            'PASSPORT_PUBLIC_KEY' => str_replace("\n", '\n', self::$agentOAuthKeys['public']),
        ];
    }

    protected function member(Workspace $workspace, User $user, WorkspaceRole $role): WorkspaceMembership
    {
        return WorkspaceMembership::create([
            'workspace_id' => $workspace->getKey(),
            'user_id' => $user->getKey(),
            'role' => $role,
        ]);
    }

    /** A public client registered the way a chat client registers itself (RFC 7591). */
    protected function registerAgentClient(string $scope, string $name = 'Synthetic agent'): string
    {
        return (string) $this->postJson('/oauth/register', [
            'client_name' => $name,
            'redirect_uris' => [self::AGENT_REDIRECT_URI],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => $scope,
        ])->assertCreated()->json('client_id');
    }

    /**
     * Show the consent screen for this client and approve it for `$workspace` (a public id;
     * null posts no choice at all). Returns the approval response.
     *
     * @param  array<string, string>  $extra  e.g. ['resource' => '...']
     * @return array{0: TestResponse, 1: string} the approval and the PKCE verifier
     */
    protected function approveAgent(User $user, string $clientId, string $scope, ?string $workspace, array $extra = []): array
    {
        // The router keeps the controller it built for an earlier request, and with it the guard
        // that request signed in to: after forgetGuards() that guard would still answer with the
        // earlier person. A new request in production builds a new controller.
        $authorize = $this->app['router']->getRoutes()->getByName('passport.authorizations.authorize');

        if ($authorize !== null) {
            $authorize->controller = null;
        }

        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

        $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::AGENT_REDIRECT_URI,
            'scope' => $scope,
            'state' => 'synthetic-state',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            ...$extra,
        ]))->assertOk();

        $approval = $this->actingAs($user)->post('/oauth/authorize', array_filter([
            'auth_token' => (string) session('authToken'),
            'workspace' => $workspace,
        ], static fn (?string $value): bool => $value !== null));

        return [$approval, $verifier];
    }

    /**
     * The whole flow: register (unless a client already registered is given), consent for
     * `$workspace`, exchange the code.
     *
     * @param  array<string, string>  $extra  authorization and token parameters, e.g. a `resource`
     * @return array{access_token: string, refresh_token: string, client_id: string}
     */
    protected function connectAgent(User $user, Workspace $workspace, string $scope, array $extra = [], ?string $clientId = null): array
    {
        $clientId ??= $this->registerAgentClient($scope);
        [$approval, $verifier] = $this->approveAgent($user, $clientId, $scope, (string) $workspace->public_id, $extra);
        $approval->assertRedirect();
        parse_str((string) parse_url((string) $approval->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query, 'Expected a code: '.(string) $approval->headers->get('Location'));

        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::AGENT_REDIRECT_URI,
            'code' => $query['code'],
            'code_verifier' => $verifier,
            ...$extra,
        ], ['Accept' => 'application/json'])->assertOk()->json();

        // A fresh guard per request, as in production: the next call authenticates afresh.
        $this->app['auth']->forgetGuards();

        return [
            'access_token' => (string) $tokens['access_token'],
            'refresh_token' => (string) $tokens['refresh_token'],
            'client_id' => $clientId,
        ];
    }

    /** @return array<string, string> */
    protected static function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    /** The REST resource identifier, for a client that asks for the REST API explicitly. */
    protected function restResource(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1';
    }

    protected function mcpResource(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/mcp';
    }
}

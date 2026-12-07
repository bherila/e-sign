<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Native;

use App\Domain\Delivery\Outbound\DestinationPolicy;
use App\Domain\Delivery\Outbound\HostResolver;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Credentials\ServiceCredentialIssuer;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Services\WorkspaceMembers;
use App\Domain\Signing\Models\Envelope;
use App\Http\Middleware\Api\ApiErrorBoundary;
use App\Http\Middleware\Api\ApiIdempotency;
use App\Http\Middleware\AuthenticateApiCaller;
use App\Http\Middleware\RequireScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeHostResolver;
use Tests\Support\ImportScenario;
use Tests\Support\InteractsWithAgentOAuth;
use Tests\Support\NativeApiScenario;
use Tests\Support\SigningFixtures;
use Tests\TestCase;

/**
 * An `Idempotency-Key` replays a response; it never replays an authorization.
 *
 * A key is owned by a caller that outlives any one decision about what that caller may do: an
 * agent's key belongs to the person, the workspace and the client, so a retry still replays
 * across a token refresh. The person's role, the scopes the latest token carries, and the
 * credential's own state are read again on every call, and a replay is the answer to a call, so
 * a caller that may no longer make the request gets the refusal and never the stored response
 * (a rotated webhook secret, here).
 */
final class IdempotencyReplayAuthorizationTest extends TestCase
{
    use InteractsWithAgentOAuth;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->app->instance(HostResolver::class, new FakeHostResolver([
            'receiver.example.test' => ['198.51.100.20'],
        ]));
        $this->app->forgetInstance(DestinationPolicy::class);
    }

    public function test_a_demoted_persons_retry_is_refused_rather_than_replayed(): void
    {
        $scenario = NativeApiScenario::create();
        $owner = User::factory()->create();
        $this->member($scenario->workspace, $owner, WorkspaceRole::Owner);
        $user = User::factory()->create();
        $membership = $this->member($scenario->workspace, $user, WorkspaceRole::Admin);

        $tokens = $this->connectAgent($user, $scenario->workspace, 'webhooks:manage', ['resource' => $this->restResource()]);
        $headers = self::bearer($tokens['access_token']);
        $endpoint = $this->endpoint($headers);

        $rotated = $this->rotate($endpoint, $headers)->assertOk();
        $secret = (string) $rotated->json('secret');
        $this->assertNotSame('', $secret);

        app(WorkspaceMembers::class)->changeRole($scenario->workspace, $owner, $membership, WorkspaceRole::Auditor);

        $this->assertRefusedWithoutSecret($this->rotate($endpoint, $headers), $secret, 'webhooks:manage');
        $this->assertSame(1, $this->rotations());
    }

    public function test_a_narrower_grant_for_the_same_client_is_refused_rather_than_replayed(): void
    {
        $scenario = NativeApiScenario::create();
        $user = User::factory()->create();
        $this->member($scenario->workspace, $user, WorkspaceRole::Admin);

        $broad = $this->connectAgent($user, $scenario->workspace, 'envelopes:read webhooks:manage', ['resource' => $this->restResource()]);
        $endpoint = $this->endpoint(self::bearer($broad['access_token']));
        $secret = (string) $this->rotate($endpoint, self::bearer($broad['access_token']))->assertOk()->json('secret');

        // The same person, workspace and client — so the same idempotency owner — consenting again
        // to less.
        $narrow = $this->connectAgent($user, $scenario->workspace, 'envelopes:read', ['resource' => $this->restResource()], $broad['client_id']);
        $this->getJson('/api/v1/me', self::bearer($narrow['access_token']))->assertOk()->assertJsonPath('scopes', ['envelopes:read']);

        $this->assertRefusedWithoutSecret($this->rotate($endpoint, self::bearer($narrow['access_token'])), $secret, 'webhooks:manage');
        $this->assertSame(1, $this->rotations());
    }

    public function test_an_authorized_retry_still_replays_the_original_response_across_a_refresh(): void
    {
        $scenario = NativeApiScenario::create();
        $user = User::factory()->create();
        $this->member($scenario->workspace, $user, WorkspaceRole::Admin);

        $tokens = $this->connectAgent($user, $scenario->workspace, 'webhooks:manage', ['resource' => $this->restResource()]);
        $endpoint = $this->endpoint(self::bearer($tokens['access_token']));
        $first = $this->rotate($endpoint, self::bearer($tokens['access_token']))->assertOk();
        $first->assertHeaderMissing(ApiErrorBoundary::REPLAY_HEADER);

        $this->app['auth']->forgetGuards();
        $refreshed = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
            'resource' => $this->restResource(),
        ], ['Accept' => 'application/json'])->assertOk()->json();

        $this->app['auth']->forgetGuards();
        $second = $this->rotate($endpoint, self::bearer((string) $refreshed['access_token']))
            ->assertOk()
            ->assertHeader(ApiErrorBoundary::REPLAY_HEADER, 'true');

        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame(1, $this->rotations());
    }

    public function test_a_retry_whose_body_needs_a_scope_the_route_does_not_name_is_refused_rather_than_replayed(): void
    {
        $scenario = NativeApiScenario::create();
        $user = User::factory()->create();
        $this->member($scenario->workspace, $user, WorkspaceRole::Owner);

        $contract = (string) $this->postJson(
            '/api/v1/contracts/import',
            ImportScenario::body('IR-1'),
            NativeApiScenario::headers($scenario->credential([Scope::ContractsWrite])),
        )->assertCreated()->json('contract.id');

        $body = [
            'document_id' => $scenario->signing->document->public_id,
            'field_schema' => SigningFixtures::singleSigner(),
            'title' => 'Synthetic agreement sent against a contract',
            'recipients' => [['id' => 'signer', 'name' => 'Sol Signer', 'email' => 'sol@signer.test']],
            'contract' => ['id' => $contract, 'kind' => 'amendment'],
        ];

        $broad = $this->connectAgent($user, $scenario->workspace, 'envelopes:write contracts:write', ['resource' => $this->restResource()]);
        $this->postJson('/api/v1/envelopes', $body, self::bearer($broad['access_token']) + ['Idempotency-Key' => 'contract-retry'])
            ->assertCreated();
        $created = Envelope::query()->count();

        $narrow = $this->connectAgent($user, $scenario->workspace, 'envelopes:write', ['resource' => $this->restResource()], $broad['client_id']);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/envelopes', $body, self::bearer($narrow['access_token']) + ['Idempotency-Key' => 'contract-retry'])
            ->assertForbidden()
            ->assertHeaderMissing(ApiErrorBoundary::REPLAY_HEADER)
            ->assertJsonPath('error.code', 'insufficient_scope')
            ->assertJsonPath('error.details.required_scope', 'contracts:write');

        $this->assertSame($created, Envelope::query()->count());
    }

    public function test_a_revoked_service_credentials_retry_is_refused_rather_than_replayed(): void
    {
        $scenario = NativeApiScenario::create();
        $issued = $scenario->credential([Scope::WebhooksManage]);
        $headers = NativeApiScenario::headers($issued);
        $endpoint = $this->endpoint($headers);
        $secret = (string) $this->rotate($endpoint, $headers)->assertOk()->json('secret');

        app(ServiceCredentialIssuer::class)->revoke($issued->credential, AuditActor::console('test'));
        $this->app['auth']->forgetGuards();

        $response = $this->rotate($endpoint, $headers)->assertUnauthorized();
        $response->assertHeaderMissing(ApiErrorBoundary::REPLAY_HEADER);
        $this->assertStringNotContainsString($secret, (string) $response->getContent());
        $this->assertSame(1, $this->rotations());
    }

    /**
     * Where the replay sits is the whole fix, so it is pinned for every route that honours a key:
     * after the caller is authenticated and after every scope the route names, in the order the
     * router actually runs them.
     */
    public function test_every_mutating_api_route_replays_only_after_its_authorization(): void
    {
        $router = app(Router::class);
        $checked = 0;

        /** @var Route $route */
        foreach ($router->getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/') || array_intersect($route->methods(), ApiIdempotency::METHODS) === []) {
                continue;
            }

            $middleware = array_values(array_map(
                static fn (mixed $entry): string => is_string($entry) ? $entry : '',
                $router->gatherRouteMiddleware($route),
            ));

            $authenticate = array_search(AuthenticateApiCaller::class, $middleware, true);

            if ($authenticate === false) {
                // Outside authentication (the signed upload PUT) a key has no owner and is not honoured.
                $this->assertNotContains(ApiIdempotency::class, $middleware, $route->uri());

                continue;
            }

            $replay = array_search(ApiIdempotency::class, $middleware, true);
            $label = implode('|', $route->methods()).' '.$route->uri();

            if ($route->uri() === 'api/v1/mcp') {
                // JSON-RPC; each write tool's key reaches the REST route it calls.
                $this->assertFalse($replay, $label);

                continue;
            }

            $this->assertNotFalse($replay, "{$label} does not honour Idempotency-Key.");
            $this->assertGreaterThan($authenticate, $replay, $label);

            $this->assertNotEmpty(array_filter(
                array_slice($middleware, 0, $replay),
                static fn (string $entry): bool => str_starts_with($entry, RequireScope::class.':'),
            ), "{$label} names no scope before the replay.");

            // The last thing before the controller, so that whatever is added to a route later
            // — a scope, a check of the body, a per-person gate — is decided before a replay.
            $this->assertSame(array_key_last($middleware), $replay, "{$label}: ".implode(', ', array_slice($middleware, $replay + 1)).' runs after the replay.');

            $checked++;
        }

        $this->assertGreaterThanOrEqual(15, $checked);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function endpoint(array $headers): string
    {
        $this->app['auth']->forgetGuards();

        return (string) $this->postJson('/api/v1/webhooks/endpoints', [
            'url' => 'https://receiver.example.test/hooks/esign',
        ], $headers)->assertCreated()->json('id');
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function rotate(string $endpoint, array $headers): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson(
            "/api/v1/webhooks/endpoints/{$endpoint}/rotate-secret",
            ['grace_hours' => 0],
            $headers + ['Idempotency-Key' => 'rotate-once'],
        );
    }

    private function assertRefusedWithoutSecret(TestResponse $response, string $secret, string $scope): void
    {
        $response->assertForbidden()
            ->assertHeaderMissing(ApiErrorBoundary::REPLAY_HEADER)
            ->assertJsonPath('error.code', 'insufficient_scope')
            ->assertJsonPath('error.details.required_scope', $scope);
        $this->assertStringNotContainsString($secret, (string) $response->getContent());
    }

    private function rotations(): int
    {
        return AuditEvent::query()->where('action', 'webhook.endpoint.secret_rotated')->count();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\OAuth;

use App\Domain\Identity\Agents\AgentPermissions;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Domain\Identity\OAuth\AgentConnection;
use App\Domain\Identity\OAuth\AgentConnections;
use App\Domain\Identity\OAuth\OAuthWorkspaceBinding;
use App\Domain\Identity\OAuth\WorkspaceBoundAccessTokenRepository;
use App\Domain\Identity\OAuth\WorkspaceBoundAuthCodeRepository;
use App\Domain\Identity\OAuth\WorkspaceBoundRefreshTokenRepository;
use App\Domain\Identity\Services\WorkspaceMembers;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use Tests\Support\InteractsWithAgentOAuth;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * Ending an agent connection is permanent for everything from before the end (issue #279,
 * docs/operations/agent-oauth.md "Generations"): a disconnect, a removal from the workspace and
 * connect turning off each advance the connection's generation, and no credential, pending
 * consent or token request in flight from an earlier generation is issued or accepted again,
 * even once the person has consented again, rejoined, or been allowed to connect again.
 *
 * The interleavings are deterministic: the request in flight is paused inside e-sign's own
 * repositories (or, for a renewal, right after the auth package consumed its refresh token),
 * the competing requests run to completion, and the paused one resumes with its own request
 * and workspace binding restored, as it would in its own PHP process.
 */
final class DurableAgentRevocationTest extends TestCase
{
    use InteractsWithAgentOAuth;
    use InteractsWithMcp;
    use RefreshDatabase;

    private const SCOPE = 'mcp:use envelopes:read envelopes:write templates:read';

    private Workspace $workspace;

    private User $owner;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->workspace = NativeApiScenario::create()->workspace;
        $this->owner = User::factory()->create();
        $this->member($this->workspace, $this->owner, WorkspaceRole::Owner);
        $this->sender = User::factory()->create();
        $this->member($this->workspace, $this->sender, WorkspaceRole::Sender);
    }

    // ------------------------------------------------------------------ the ordinary flow

    public function test_every_credential_carries_its_connections_generation_and_keeps_working(): void
    {
        $tokens = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $renewed = $this->refresh($tokens)->assertOk()->json();
        $again = $this->refresh(['client_id' => $tokens['client_id'], 'refresh_token' => (string) $renewed['refresh_token']])->assertOk()->json();

        $this->callMcp((string) $again['access_token'])->assertOk();
        $this->assertSame(0, AgentConnection::query()->sole()->generation);

        foreach ([Passport::authCode(), Passport::token(), Passport::refreshToken()] as $model) {
            $this->assertSame(0, $model->newQuery()->whereNull('agent_connection_generation')->count(), $model->getTable());
            $this->assertSame(0, $model->newQuery()->where('agent_connection_generation', '!=', 0)->count(), $model->getTable());
        }
    }

    public function test_a_disconnect_ends_only_that_connection_and_a_fresh_consent_works_at_the_next_generation(): void
    {
        $other = NativeApiScenario::create()->workspace;
        $this->member($other, $this->sender, WorkspaceRole::Sender);
        $here = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $there = $this->connectAgent($this->sender, $other, self::SCOPE, clientId: $here['client_id']);
        $otherClient = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);

        $this->disconnect($here['client_id']);

        $this->callMcp($here['access_token'])->assertUnauthorized();
        $this->refresh($here)->assertStatus(400);
        $this->callMcp($there['access_token'])->assertOk();
        $this->refresh($there)->assertOk();
        $this->callMcp($otherClient['access_token'])->assertOk();
        $this->refresh($otherClient)->assertOk();

        $again = $this->connectAgent($this->sender, $this->workspace, self::SCOPE, clientId: $here['client_id']);
        $this->callMcp($again['access_token'])->assertOk();
        $renewed = $this->refresh($again)->assertOk()->json();
        $this->callMcp((string) $renewed['access_token'])->assertOk();
        $this->assertSame(1, $this->connection($here['client_id'])->generation);
        $this->assertSame(1, (int) Passport::token()->newQuery()->whereKey($this->tokenId((string) $renewed['access_token']))->value('agent_connection_generation'));
    }

    // ------------------------------------------------------------------ requests in flight

    /** Refresh consumed, then a disconnect and a fresh consent, then the renewal resumes. */
    public function test_a_renewal_that_consumed_its_refresh_token_issues_nothing_after_a_disconnect_and_fresh_consent(): void
    {
        $old = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $fresh = null;

        $this->afterRefreshTokenConsumed(function () use ($old, &$fresh): void {
            $this->disconnect($old['client_id']);
            $fresh = $this->connectAgent($this->sender, $this->workspace, self::SCOPE, clientId: $old['client_id']);
        });

        $this->refresh($old)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertIsArray($fresh);
        $this->assertOnlyLive($fresh);
        $this->callMcp($fresh['access_token'])->assertOk();
        $this->refresh($fresh)->assertOk();
    }

    /** Code validated, then a disconnect and a fresh consent, then the exchange resumes. */
    public function test_a_code_exchange_in_flight_issues_nothing_after_a_disconnect_and_fresh_consent(): void
    {
        $clientId = $this->registerAgentClient(self::SCOPE);
        $this->connectAgent($this->sender, $this->workspace, self::SCOPE, clientId: $clientId);
        [$code, $verifier] = $this->consent($clientId);
        $fresh = null;

        $this->pauseBeforeStoring(AccessTokenRepository::class, function () use ($clientId, &$fresh): void {
            $this->disconnect($clientId);
            $fresh = $this->connectAgent($this->sender, $this->workspace, self::SCOPE, clientId: $clientId);
        });

        $this->exchange($clientId, $code, $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertIsArray($fresh);
        $this->assertOnlyLive($fresh);
        $this->callMcp($fresh['access_token'])->assertOk();
    }

    /** Consent approved and its generation captured, then connect off and on, then the code is stored. */
    public function test_a_consent_approved_before_connect_was_turned_off_and_on_again_issues_no_code(): void
    {
        $clientId = $this->registerAgentClient(self::SCOPE);

        $this->pauseBeforeStoring(AuthCodeRepository::class, function (): void {
            $membership = $this->membership();
            app(AgentPermissions::class)->setCeilings($this->workspace, $this->owner, $membership, false, null);
            app(AgentPermissions::class)->setCeilings($this->workspace, $this->owner, $membership->fresh() ?? $membership, true, null);
        });

        [$approval] = $this->approveAgent($this->sender, $clientId, self::SCOPE, (string) $this->workspace->public_id);

        $this->assertStringNotContainsString('code=', (string) $approval->headers->get('Location'));
        $this->assertSame(0, Passport::authCode()->newQuery()->count());
        $this->assertSame(1, $this->connection($clientId)->generation);

        // Connect is on again: a new consent works, at the new generation.
        $this->flushRepositories();
        $fresh = $this->connectAgent($this->sender, $this->workspace, self::SCOPE, clientId: $clientId);
        $this->callMcp($fresh['access_token'])->assertOk();
    }

    /** Access token stored, then the member removed, then the refresh token stored; then they rejoin. */
    public function test_a_renewal_interrupted_by_a_removal_leaves_nothing_to_renew_after_rejoining(): void
    {
        $old = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);

        $this->pauseBeforeStoring(RefreshTokenRepository::class, function (): void {
            app(WorkspaceMembers::class)->remove($this->workspace, $this->owner, $this->membership());
        });

        $renewal = $this->refresh($old);
        $renewal->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // They rejoin: nothing from before renews or calls.
        $this->member($this->workspace, $this->sender, WorkspaceRole::Sender);
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('revoked', false)->count());
        $this->assertSame(0, Passport::token()->newQuery()->where('revoked', false)->count());
        $this->refresh($old)->assertStatus(400);
        $this->callMcp($old['access_token'])->assertUnauthorized();

        // Consenting again after rejoining works, at the generation the removal began.
        $this->flushRepositories();
        $fresh = $this->connectAgent($this->sender, $this->workspace, self::SCOPE, clientId: $old['client_id']);
        $this->callMcp($fresh['access_token'])->assertOk();
        $this->refresh($fresh)->assertOk();
        $this->assertSame(1, $this->connection($old['client_id'])->generation);
    }

    /** A pending consent on a connection already disconnected, then a removal and a rejoin. */
    public function test_a_pending_code_from_before_a_removal_is_refused_after_rejoining(): void
    {
        $clientId = $this->registerAgentClient(self::SCOPE);
        $this->connectAgent($this->sender, $this->workspace, self::SCOPE, clientId: $clientId);
        $this->disconnect($clientId);
        [$code, $verifier] = $this->consent($clientId);

        app(WorkspaceMembers::class)->remove($this->workspace, $this->owner, $this->membership());
        $this->member($this->workspace, $this->sender, WorkspaceRole::Sender);
        // Whatever revoked the code, its generation alone now refuses it.
        Passport::authCode()->newQuery()->update(['revoked' => false]);

        $this->exchange($clientId, $code, $verifier)->assertStatus(400);
        $this->assertSame(0, Passport::token()->newQuery()->where('revoked', false)->count());
        $this->assertSame(2, $this->connection($clientId)->generation);
    }

    // ------------------------------------------------------------------ credentials that survived an end

    public function test_restoring_connect_does_not_revive_a_credential_that_outlived_turning_it_off(): void
    {
        $old = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $membership = $this->membership();
        app(AgentPermissions::class)->setCeilings($this->workspace, $this->owner, $membership, false, null);
        app(AgentPermissions::class)->setCeilings($this->workspace, $this->owner, $membership->fresh() ?? $membership, true, null);

        // However it escaped the sweep, a credential from before is refused once connect is back.
        Passport::token()->newQuery()->update(['revoked' => false]);
        Passport::refreshToken()->newQuery()->update(['revoked' => false]);

        $this->callMcp($old['access_token'])->assertUnauthorized();
        $this->refresh($old)->assertStatus(400);

        $fresh = $this->connectAgent($this->sender, $this->workspace, self::SCOPE, clientId: $old['client_id']);
        $this->callMcp($fresh['access_token'])->assertOk();
        $this->refresh($fresh)->assertOk();
    }

    public function test_a_refresh_token_keeps_its_generation_through_a_purge_and_is_refused_without_its_access_token(): void
    {
        $tokens = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        Passport::token()->newQuery()->update(['expires_at' => CarbonImmutable::now()->subDays(30)]);

        // The purge keeps an expired access token while its refresh token is live.
        $this->artisan('passport:purge')->assertSuccessful();
        $this->assertTrue(Passport::token()->newQuery()->whereKey($this->tokenId($tokens['access_token']))->exists());

        $renewed = $this->refresh($tokens)->assertOk()->json();
        $this->callMcp((string) $renewed['access_token'])->assertOk();

        // Passport refuses a refresh token whose access token row is gone.
        Passport::token()->newQuery()->delete();
        $this->refresh($renewed + ['client_id' => $tokens['client_id']])->assertStatus(400);

        // Once the connection is ended, an orphaned refresh token stays dead after reconnecting.
        $orphan = $this->connectAgent($this->sender, $this->workspace, self::SCOPE, clientId: $tokens['client_id']);
        Passport::token()->newQuery()->whereKey($this->tokenId($orphan['access_token']))->delete();
        $this->disconnect($tokens['client_id']);
        $this->connectAgent($this->sender, $this->workspace, self::SCOPE, clientId: $tokens['client_id']);
        Passport::refreshToken()->newQuery()->update(['revoked' => false]);

        $this->refresh($orphan)->assertStatus(400);
    }

    public function test_a_credential_with_no_generation_is_refused(): void
    {
        $tokens = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        Passport::token()->newQuery()->update(['agent_connection_generation' => null]);
        Passport::refreshToken()->newQuery()->update(['agent_connection_generation' => null]);

        $this->callMcp($tokens['access_token'])->assertUnauthorized();
        $this->refresh($tokens)->assertStatus(400);
    }

    // ------------------------------------------------------------------ the backfill

    public function test_the_backfill_stamps_only_credentials_of_live_connections_and_never_again(): void
    {
        $live = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $ended = $this->connectAgent($this->owner, $this->workspace, self::SCOPE);
        AgentConnection::query()->where('user_id', $this->owner->getKey())->update(['disconnected_at' => CarbonImmutable::now()]);
        $stale = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        AgentConnection::query()->where('client_id', $stale['client_id'])->update(['created_at' => CarbonImmutable::now()->addMinute()]);
        foreach ([Passport::authCode(), Passport::token(), Passport::refreshToken()] as $model) {
            $model->newQuery()->update(['agent_connection_generation' => null]);
        }

        $this->runBackfill();

        $this->assertSame(0, (int) Passport::token()->newQuery()->whereKey($this->tokenId($live['access_token']))->value('agent_connection_generation'));
        $this->assertSame(1, Passport::refreshToken()->newQuery()->where('client_id', $live['client_id'])->whereNotNull('agent_connection_generation')->count());
        $this->assertNull(Passport::token()->newQuery()->whereKey($this->tokenId($ended['access_token']))->value('agent_connection_generation'));
        $this->assertNull(Passport::token()->newQuery()->whereKey($this->tokenId($stale['access_token']))->value('agent_connection_generation'));
        $this->callMcp($live['access_token'])->assertOk();
        $this->callMcp($stale['access_token'])->assertUnauthorized();

        // A rerun changes nothing it already decided, and never lowers a generation.
        AgentConnection::query()->where('client_id', $live['client_id'])->update(['generation' => 3]);
        $this->runBackfill();
        $this->assertSame(3, $this->connection($live['client_id'])->generation);
        $this->assertSame(0, (int) Passport::token()->newQuery()->whereKey($this->tokenId($live['access_token']))->value('agent_connection_generation'));
        $this->callMcp($live['access_token'])->assertUnauthorized();
    }

    public function test_the_backfill_stamps_a_live_refresh_token_whose_access_token_has_expired(): void
    {
        $idle = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        Passport::token()->newQuery()->whereKey($this->tokenId($idle['access_token']))->update(['expires_at' => CarbonImmutable::now()->subMinute()]);
        foreach ([Passport::authCode(), Passport::token(), Passport::refreshToken()] as $model) {
            $model->newQuery()->update(['agent_connection_generation' => null]);
        }

        $this->runBackfill();

        $this->assertSame(0, (int) Passport::refreshToken()->newQuery()->where('client_id', $idle['client_id'])->value('agent_connection_generation'));
        $this->refresh($idle)->assertOk();
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Run `$meanwhile` once, right after the auth package's rotation has consumed the presented
     * refresh token and before anything is issued in its place.
     */
    private function afterRefreshTokenConsumed(Closure $meanwhile): void
    {
        $armed = true;

        DB::listen(function (QueryExecuted $query) use (&$armed, $meanwhile): void {
            if (! $armed
                || ! str_starts_with(strtolower($query->sql), 'update')
                || ! str_contains($query->sql, 'oauth_refresh_tokens')
                || preg_match('/["`]revoked["`] = \?/', $query->sql) !== 1) {
                return;
            }

            $armed = false;
            $this->meanwhile($meanwhile);
        });
    }

    /**
     * Bind e-sign's repository for `$abstract` with a pause just before it stores its credential
     * (a refresh token: just before it is made, once its access token is stored), in which
     * `$meanwhile` runs once.
     *
     * @param  class-string  $abstract
     */
    private function pauseBeforeStoring(string $abstract, Closure $meanwhile): void
    {
        $pause = function () use ($meanwhile): void {
            $this->meanwhile($meanwhile);
        };

        $this->app->bind($abstract, static fn ($app): object => match ($abstract) {
            AccessTokenRepository::class => new class($app->make(Dispatcher::class), $pause) extends WorkspaceBoundAccessTokenRepository
            {
                private bool $paused = false;

                public function __construct(Dispatcher $events, private readonly Closure $pause)
                {
                    parent::__construct($events);
                }

                protected function persistResourceAccessToken(AccessTokenEntityInterface $accessTokenEntity, ?string $resource, bool $hasResourceColumn): void
                {
                    if (! $this->paused) {
                        $this->paused = true;
                        ($this->pause)();
                    }

                    parent::persistResourceAccessToken($accessTokenEntity, $resource, $hasResourceColumn);
                }
            },
            RefreshTokenRepository::class => new class($app->make(Dispatcher::class), $pause) extends WorkspaceBoundRefreshTokenRepository
            {
                private bool $paused = false;

                public function __construct(Dispatcher $events, private readonly Closure $pause)
                {
                    parent::__construct($events);
                }

                // After the access token is stored and before the refresh token's family
                // transaction begins, so what runs meanwhile commits on its own, as it would.
                public function getNewRefreshToken(): ?RefreshTokenEntityInterface
                {
                    if (! $this->paused) {
                        $this->paused = true;
                        ($this->pause)();
                    }

                    return parent::getNewRefreshToken();
                }
            },
            AuthCodeRepository::class => new class($pause) extends WorkspaceBoundAuthCodeRepository
            {
                private bool $paused = false;

                public function __construct(private readonly Closure $pause) {}

                protected function persistResourceAuthCode(AuthCodeEntityInterface $authCodeEntity, ?string $resource, bool $hasResourceColumn, array $scopeIdentifiers): void
                {
                    if (! $this->paused) {
                        $this->paused = true;
                        ($this->pause)();
                    }

                    parent::persistResourceAuthCode($authCodeEntity, $resource, $hasResourceColumn, $scopeIdentifiers);
                }
            },
        });

        $this->flushServer();
    }

    /** Back to the application's own repositories. */
    private function flushRepositories(): void
    {
        $this->app->bind(AccessTokenRepository::class, WorkspaceBoundAccessTokenRepository::class);
        $this->app->bind(AuthCodeRepository::class, WorkspaceBoundAuthCodeRepository::class);
        $this->app->bind(RefreshTokenRepository::class, WorkspaceBoundRefreshTokenRepository::class);
        $this->flushServer();
    }

    /** Rebuilt with the current bindings: the server, and the controllers the routes keep. */
    private function flushServer(): void
    {
        $this->app->forgetInstance(AuthorizationServer::class);

        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
    }

    /**
     * Other requests run to completion while this one is paused, each in its own request scope,
     * as they would in their own PHP processes; then this one resumes with its own.
     */
    private function meanwhile(Closure $other): void
    {
        $request = app('request');
        $binding = app(OAuthWorkspaceBinding::class);
        $this->app->forgetInstance(OAuthWorkspaceBinding::class);

        $other();

        $this->app['auth']->forgetGuards();
        $this->app->instance('request', $request);
        $this->app->instance(OAuthWorkspaceBinding::class, $binding);
    }

    /**
     * Approve a consent without exchanging its code.
     *
     * @return array{0: string, 1: string} the code and its PKCE verifier
     */
    private function consent(string $clientId): array
    {
        [$approval, $verifier] = $this->approveAgent($this->sender, $clientId, self::SCOPE, (string) $this->workspace->public_id);
        parse_str((string) parse_url((string) $approval->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query);

        return [(string) $query['code'], $verifier];
    }

    private function exchange(string $clientId, string $code, string $verifier): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::AGENT_REDIRECT_URI,
            'code' => $code,
            'code_verifier' => $verifier,
        ], ['Accept' => 'application/json']);
    }

    /** @param  array{client_id: string, refresh_token: string}  $tokens */
    private function refresh(array $tokens): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
        ], ['Accept' => 'application/json']);
    }

    private function callMcp(string $accessToken): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->mcp('Bearer '.$accessToken, 'tools/list');
    }

    private function disconnect(string $clientId): void
    {
        app(AgentConnections::class)->disconnect($this->workspace, $this->connection($clientId), $this->sender);
    }

    private function connection(string $clientId): AgentConnection
    {
        return AgentConnection::query()
            ->where('workspace_id', $this->workspace->getKey())
            ->where('user_id', $this->sender->getKey())
            ->where('client_id', $clientId)
            ->sole();
    }

    private function membership(): WorkspaceMembership
    {
        $membership = WorkspaceMembership::query()
            ->where('workspace_id', $this->workspace->getKey())
            ->where('user_id', $this->sender->getKey())
            ->first();
        $this->assertInstanceOf(WorkspaceMembership::class, $membership);

        return $membership;
    }

    /** The access token's id, from its JWT. */
    private function tokenId(string $accessToken): string
    {
        $payload = json_decode((string) base64_decode(strtr(explode('.', $accessToken)[1], '-_', '+/')), true);

        return (string) ($payload['jti'] ?? '');
    }

    /**
     * Only this grant's access and refresh token are still unrevoked in the workspace.
     *
     * @param  array{access_token: string, refresh_token: string, client_id: string}  $tokens
     */
    private function assertOnlyLive(array $tokens): void
    {
        $access = Passport::token()->newQuery()->where('workspace_id', $this->workspace->getKey())->where('revoked', false)->pluck('id')->all();
        $this->assertSame([$this->tokenId($tokens['access_token'])], $access);
        $this->assertSame(1, Passport::refreshToken()->newQuery()->where('workspace_id', $this->workspace->getKey())->where('revoked', false)->count());
        $this->assertSame([$access[0]], Passport::refreshToken()->newQuery()->where('workspace_id', $this->workspace->getKey())->where('revoked', false)->pluck('access_token_id')->all());
    }

    private function runBackfill(): void
    {
        $migration = require database_path('migrations/2026_12_21_000001_add_agent_connection_generations.php');
        (fn () => $this->backfill())->call($migration);
    }
}

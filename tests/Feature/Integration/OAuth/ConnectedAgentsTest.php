<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\OAuth;

use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\OAuth\AgentConnection;
use App\Domain\Identity\OAuth\AgentConnections;
use App\Domain\Identity\OAuth\OAuthWorkspaceBinding;
use App\Domain\Identity\OAuth\WorkspaceBoundRefreshTokenRepository;
use App\Domain\Identity\Services\WorkspaceMembers;
use App\Http\Controllers\Agents\ConnectedAgentsController;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Tests\Support\InteractsWithAgentOAuth;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * The Connected agents page (issue #243, docs/operations/workspace-settings.md "Connected
 * agents"): who sees which connections and credentials, who may disconnect or revoke what, that a
 * disconnect is final for the token and its refresh, that nothing crosses a workspace, and that
 * every action is audited.
 */
final class ConnectedAgentsTest extends TestCase
{
    use InteractsWithAgentOAuth;
    use InteractsWithMcp;
    use RefreshDatabase;

    protected array $envOverrides = ['OAUTH_SERVER_ENABLED' => 'true'];

    private const SCOPE = 'mcp:use envelopes:read envelopes:write templates:read';

    private NativeApiScenario $scenario;

    private Workspace $workspace;

    private User $owner;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useAgentOAuthKeys();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
        $this->workspace = $this->scenario->workspace;
        $this->owner = User::factory()->create(['name' => 'Example Owner']);
        $this->member($this->workspace, $this->owner, WorkspaceRole::Owner);
        $this->sender = User::factory()->create(['name' => 'Example Sender']);
        $this->member($this->workspace, $this->sender, WorkspaceRole::Sender);
    }

    // ------------------------------------------------------------------ listing

    public function test_an_owner_sees_every_connection_and_the_mcp_credentials_with_scopes_after_the_role_ceiling(): void
    {
        $auditor = User::factory()->create(['name' => 'Example Auditor']);
        $this->member($this->workspace, $auditor, WorkspaceRole::Auditor);
        $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $auditorTokens = $this->connectAgent($auditor, $this->workspace, self::SCOPE);

        $agent = $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead], label: 'Reporting agent');
        $this->scenario->credential([Scope::EnvelopesRead], label: 'Plain integration');
        $revoked = $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead], label: 'Old agent');
        $revoked->credential->forceFill(['revoked_at' => now()])->save();

        // Used once: the page says when.
        $this->travel(5)->minutes();
        $this->mcp('Bearer '.$auditorTokens['access_token'], 'tools/list')->assertOk();

        $page = $this->actingAs($this->owner)->getJson($this->url())->assertOk();

        $page->assertJsonPath('viewer.managesAgents', true)
            ->assertJsonPath('mcp.workspaceEnabled', true)
            ->assertJsonPath('me.permissions.mayConnect', true)
            ->assertJsonPath('me.permissions.maySend', false);
        $connections = collect($page->json('connections'))->keyBy('person.name');
        $this->assertSame(['Example Auditor', 'Example Sender'], $connections->keys()->all(), 'the one used most recently first');

        // An auditor's connection may only read, whatever it was granted.
        $this->assertSame(['envelopes:read', 'templates:read', 'mcp:use'], $connections['Example Auditor']['scopes']);
        $this->assertSame('Auditor', $connections['Example Auditor']['role']);
        $this->assertSame('mcp', $connections['Example Auditor']['resource']);
        $this->assertSame('Synthetic agent', $connections['Example Auditor']['client']['name']);
        $this->assertSame('2026-06-15T12:05:00+00:00', $connections['Example Auditor']['lastUsedAt']);
        $this->assertSame('2026-06-15T12:00:00+00:00', $connections['Example Auditor']['createdAt']);
        $this->assertSame(['envelopes:read', 'envelopes:write', 'templates:read', 'mcp:use'], $connections['Example Sender']['scopes']);
        $this->assertNull($connections['Example Sender']['lastUsedAt']);
        $this->assertNotNull($connections['Example Sender']['disconnectUrl']);

        // Only the usable credential holding mcp:use.
        $page->assertJsonCount(1, 'credentials')
            ->assertJsonPath('credentials.0.prefix', $agent->credential->prefix)
            ->assertJsonPath('credentials.0.label', 'Reporting agent')
            ->assertJsonPath('credentials.0.scopes', ['envelopes:read', 'mcp:use']);

        // The page itself renders for a signed-in member.
        $this->actingAs($this->owner)->get($this->url())->assertOk()->assertSee('Connected agents');
    }

    public function test_a_member_sees_only_their_own_connections_and_no_credentials(): void
    {
        $this->connectAgent($this->owner, $this->workspace, self::SCOPE);
        $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead]);

        $page = $this->actingAs($this->sender)->getJson($this->url())->assertOk()
            ->assertJsonPath('viewer.managesAgents', false)
            ->assertJsonPath('credentials', null)
            ->assertJsonPath('urls.settings', null)
            ->assertJsonCount(1, 'connections')
            ->assertJsonPath('connections.0.person.isYou', true);

        $this->assertSame('Example Sender', $page->json('connections.0.person.name'));
    }

    public function test_nothing_crosses_a_workspace(): void
    {
        $other = NativeApiScenario::create();
        $this->member($other->workspace, $this->sender, WorkspaceRole::Owner);
        $elsewhere = $this->connectAgent($this->sender, $other->workspace, self::SCOPE);
        $otherCredential = $other->credential([Scope::McpUse, Scope::EnvelopesRead]);

        // The sender owns the other workspace; its connection and credential are not this one's.
        $this->actingAs($this->owner)->getJson($this->url())->assertOk()
            ->assertJsonCount(0, 'connections')
            ->assertJsonCount(0, 'credentials');

        $foreign = AgentConnection::query()->where('workspace_id', $other->workspace->getKey())->sole();
        $this->actingAs($this->owner)->deleteJson($this->url('/connections/'.$foreign->public_id))->assertNotFound();
        $this->actingAs($this->owner)->deleteJson($this->url('/credentials/'.$otherCredential->credential->prefix))->assertNotFound();

        // A workspace the caller is not in is a 404, not a 403.
        $stranger = User::factory()->create();
        $this->actingAs($stranger)->getJson($this->url())->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->mcp('Bearer '.$elsewhere['access_token'], 'tools/list')->assertOk();
        $this->getJson('/api/v1/me', NativeApiScenario::headers($otherCredential))->assertOk();
    }

    // ------------------------------------------------------------------ disconnecting

    public function test_a_person_disconnects_their_own_connection_and_its_token_and_refresh_are_refused(): void
    {
        $tokens = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $this->mcp('Bearer '.$tokens['access_token'], 'tools/list')->assertOk();
        $connection = AgentConnection::query()->sole();

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->sender)->deleteJson($this->url('/connections/'.$connection->public_id))
            ->assertOk()
            ->assertJsonCount(0, 'connections');

        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->mcp('Bearer '.$tokens['access_token'], 'tools/list')->assertUnauthorized();
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
        ], ['Accept' => 'application/json'])->assertStatus(400);

        $event = AuditEvent::query()->where('action', AgentConnections::DISCONNECTED_ACTION)->sole();
        $this->assertSame('user', $event->actor_type);
        $this->assertSame((string) $this->sender->getKey(), $event->actor_id);
        $this->assertSame($this->workspace->public_id, $event->payload['workspace']);
        $this->assertSame($connection->public_id, $event->payload['connection']);
        $this->assertSame($this->sender->getKey(), $event->payload['user_id']);
        $this->assertTrue($event->payload['own']);
        $this->assertSame(['id' => $tokens['client_id'], 'name' => 'Synthetic agent'], $event->payload['oauth_client']);
        $this->assertSame(1, $event->payload['access_tokens_revoked']);
        // The row stays, marked, so a token request already in flight cannot bring it back.
        $this->assertNotNull($connection->fresh()?->disconnected_at);
        $this->assertSame([], app(AgentConnections::class)->live($this->workspace));

        // Disconnecting again is a 404: there is nothing live to end.
        $this->actingAs($this->sender)->deleteJson($this->url('/connections/'.$connection->public_id))->assertNotFound();
    }

    public function test_a_disconnect_while_a_renewal_is_in_flight_leaves_the_agent_nothing(): void
    {
        $tokens = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $connection = AgentConnection::query()->sole();
        $workspace = $this->workspace;
        $sender = $this->sender;

        // The renewal validates its refresh token, then the person disconnects before the new
        // tokens are stored: the window between the two that the disconnect cannot see into.
        $this->app->bind(RefreshTokenRepository::class, static fn ($app): RefreshTokenRepository => new class($app->make(Dispatcher::class), static function () use ($workspace, $connection, $sender): void {
            app(AgentConnections::class)->disconnect($workspace, $connection, $sender);
        }) extends WorkspaceBoundRefreshTokenRepository
        {

            private bool $raced = false;

            public function __construct(Dispatcher $events, private readonly Closure $race)
            {
                parent::__construct($events);
            }

            protected function isApplicationRefreshTokenRevoked(string $tokenId): bool
            {
                $revoked = parent::isApplicationRefreshTokenRevoked($tokenId);

                if (! $revoked && ! $this->raced) {
                    $this->raced = true;
                    ($this->race)();
                }

                return $revoked;
            }
        });
        // Rebuilt with it: the server, and the token controller the route keeps from earlier requests.
        $this->app->forgetInstance(AuthorizationServer::class);
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }

        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
        ], ['Accept' => 'application/json'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertSame(0, Passport::token()->newQuery()->where('workspace_id', $workspace->getKey())->where('revoked', false)->count());
        $this->assertSame(0, Passport::refreshToken()->newQuery()->where('workspace_id', $workspace->getKey())->where('revoked', false)->count());
        $this->assertSame([], app(AgentConnections::class)->live($workspace));
        $this->assertNotNull($connection->fresh()?->disconnected_at);
    }

    public function test_a_disconnected_connection_issues_nothing_but_to_a_fresh_consent(): void
    {
        $tokens = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $connection = AgentConnection::query()->sole();
        $spentCode = (string) Passport::authCode()->newQuery()->value('id');
        app(AgentConnections::class)->disconnect($this->workspace, $connection, $this->sender);

        $connections = app(AgentConnections::class);
        $binding = app(OAuthWorkspaceBinding::class);
        $stored = false;
        $store = static function () use (&$stored): void {
            $stored = true;
        };
        $issue = fn () => $connections->issueAccessToken((int) $this->workspace->getKey(), $this->sender->getKey(), $tokens['client_id'], 'mcp', ['mcp:use'], $store);

        // A renewal, and a code exchange whose code the disconnect revoked: both validated
        // before the disconnect, both refused after it.
        $binding->set($this->workspace);
        $this->assertRefused($issue);
        $binding->exchangingCode($spentCode);
        $this->assertRefused($issue);
        // A refresh token stored after its access token, with the disconnect in between.
        $this->assertRefused(fn () => $connections->issueRefreshToken((int) $this->workspace->getKey(), $this->sender->getKey(), $tokens['client_id'], $store));
        $this->assertFalse($stored);
        $this->assertNotNull($connection->fresh()?->disconnected_at);

        // Consenting again connects it again, as the same connection, made afresh.
        $this->travel(5)->minutes();
        $again = $this->connectAgent($this->sender, $this->workspace, self::SCOPE, clientId: $tokens['client_id']);
        $connection = $connection->fresh();
        $this->assertNull($connection?->disconnected_at);
        $this->assertSame(CarbonImmutable::now()->getTimestamp(), $connection?->created_at->getTimestamp());
        $this->assertCount(1, $connections->live($this->workspace));

        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->mcp('Bearer '.$again['access_token'], 'tools/list')->assertOk();
    }

    public function test_connections_made_before_the_console_are_found_from_their_refresh_tokens_too(): void
    {
        $tokens = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        // The access token has been purged; only its refresh token can still renew.
        Passport::token()->newQuery()->delete();
        AgentConnection::query()->delete();

        $migration = require database_path('migrations/2026_12_15_000002_create_agent_connections_table.php');
        (fn () => $this->backfill())->call($migration);

        $connection = AgentConnection::query()->sole();
        $this->assertSame((int) $this->workspace->getKey(), $connection->workspace_id);
        $this->assertSame($this->sender->getKey(), $connection->user_id);
        $this->assertSame($tokens['client_id'], $connection->client_id);
        $this->assertNull($connection->disconnected_at);
    }

    /** @param  Closure(): mixed  $issue */
    private function assertRefused(Closure $issue): void
    {
        try {
            $issue();
        } catch (OAuthServerException $refused) {
            $this->assertSame('invalid_grant', $refused->getErrorType());

            return;
        }

        $this->fail('A disconnected connection issued a token.');
    }

    public function test_only_owners_and_administrators_disconnect_someone_elses_connection(): void
    {
        $owners = $this->connectAgent($this->owner, $this->workspace, self::SCOPE);
        $senders = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $ownerConnection = AgentConnection::query()->where('user_id', $this->owner->getKey())->sole();
        $senderConnection = AgentConnection::query()->where('user_id', $this->sender->getKey())->sole();

        $this->actingAs($this->sender)->deleteJson($this->url('/connections/'.$ownerConnection->public_id))->assertForbidden();

        $admin = User::factory()->create();
        $this->member($this->workspace, $admin, WorkspaceRole::Admin);
        $this->actingAs($admin)->deleteJson($this->url('/connections/'.$senderConnection->public_id))->assertOk()
            ->assertJsonCount(1, 'connections');

        $event = AuditEvent::query()->where('action', AgentConnections::DISCONNECTED_ACTION)->sole();
        $this->assertSame((string) $admin->getKey(), $event->actor_id);
        $this->assertFalse($event->payload['own']);
        $this->assertSame($this->sender->getKey(), $event->payload['user_id']);

        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->mcp('Bearer '.$senders['access_token'], 'tools/list')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->mcp('Bearer '.$owners['access_token'], 'tools/list')->assertOk();
    }

    public function test_disconnecting_a_client_here_leaves_the_same_clients_connection_to_another_workspace(): void
    {
        $other = NativeApiScenario::create();
        $this->member($other->workspace, $this->sender, WorkspaceRole::Sender);
        $here = $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $there = $this->connectAgent($this->sender, $other->workspace, self::SCOPE, clientId: $here['client_id']);

        $connection = AgentConnection::query()->where('workspace_id', $this->workspace->getKey())->sole();
        $this->actingAs($this->sender)->deleteJson($this->url('/connections/'.$connection->public_id))->assertOk();

        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->mcp('Bearer '.$here['access_token'], 'tools/list')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->mcp('Bearer '.$there['access_token'], 'tools/list')->assertOk();
        $this->assertSame(1, Passport::token()->newQuery()->where('workspace_id', $other->workspace->getKey())->where('revoked', false)->count());
    }

    public function test_a_removed_member_leaves_no_connection_behind(): void
    {
        $this->connectAgent($this->sender, $this->workspace, self::SCOPE);
        $membership = $this->workspace->membershipFor($this->sender);
        $this->assertNotNull($membership);

        app(WorkspaceMembers::class)->remove($this->workspace, $this->owner, $membership);

        $this->assertNull(AgentConnection::query()->first());
        $this->actingAs($this->owner)->getJson($this->url())->assertOk()->assertJsonCount(0, 'connections');
    }

    // ------------------------------------------------------------------ revoking a credential

    public function test_an_owner_or_administrator_revokes_an_agent_credential_and_nobody_else_may(): void
    {
        $agent = $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead], label: 'Reporting agent');
        $integration = $this->scenario->credential([Scope::EnvelopesRead], label: 'Plain integration');
        $prefix = $agent->credential->prefix;

        $this->actingAs($this->sender)->deleteJson($this->url('/credentials/'.$prefix))->assertForbidden();
        // Not an agent's credential: not this page's to revoke.
        $this->actingAs($this->owner)->deleteJson($this->url('/credentials/'.$integration->credential->prefix))->assertNotFound();

        $admin = User::factory()->create();
        $this->member($this->workspace, $admin, WorkspaceRole::Admin);
        $this->actingAs($admin)->deleteJson($this->url('/credentials/'.$prefix))->assertOk()->assertJsonCount(0, 'credentials');

        auth()->logout();
        $this->mcp($agent, 'tools/list')->assertUnauthorized();
        $this->getJson('/api/v1/me', NativeApiScenario::headers($agent))->assertUnauthorized();
        $this->getJson('/api/v1/me', NativeApiScenario::headers($integration))->assertOk();

        $event = AuditEvent::query()->where('action', 'identity.service_credential_revoked')->sole();
        $this->assertSame((string) $admin->getKey(), $event->actor_id);
        $this->assertSame($prefix, $event->payload['credential_prefix']);
        $this->assertSame(ConnectedAgentsController::REVOKE_REASON, $event->payload['reason']);

        // Revoked is gone from the page, and a second revoke finds nothing.
        $this->actingAs($admin)->deleteJson($this->url('/credentials/'.$prefix))->assertNotFound();
    }

    private function url(string $suffix = ''): string
    {
        return '/workspaces/'.$this->workspace->public_id.'/agents'.$suffix;
    }
}

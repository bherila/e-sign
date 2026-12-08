<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\OAuth;

use App\Domain\Delivery\Webhooks\Models\WebhookEndpoint;
use App\Domain\Identity\Agents\AgentPermissions;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Services\WorkspaceMembers;
use App\Http\Middleware\OAuth\PrepareAgentAuthorization;
use App\Models\User;
use BWH\Auth\Testing\AssertsAgentOAuthContract;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\Support\InteractsWithAgentOAuth;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * Per-person OAuth for agents (issue #242, docs/api/mcp-v1.md "Connecting with OAuth").
 *
 * A person connects a chat client to one workspace. The connection never acts outside it,
 * never does more than the person's role in it allows (checked on every call, so a role change
 * or removal takes effect at once), and its token reaches only the resource it was issued for.
 * Service credentials are untouched and keep working on both endpoints.
 */
final class AgentOAuthTest extends TestCase
{
    use AssertsAgentOAuthContract;
    use InteractsWithAgentOAuth;
    use InteractsWithMcp;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
    }

    // ------------------------------------------------------------------ discovery and connection

    public function test_discovery_and_each_endpoints_challenge_name_its_own_resource(): void
    {
        $this->assertAgentOAuthDiscovery();
        $this->assertProtectedResourceChallenge('POST', '/api/v1/mcp', $this->mcpResource());
        $this->assertProtectedResourceChallenge('GET', '/api/v1/me', $this->restResource());

        // The compatibility facade's admission scope is never offered to an agent.
        $metadata = $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->json();
        $this->assertNotContains(Scope::CompatFirmaV1->value, $metadata['scopes_supported'] ?? []);
        $this->assertContains(Scope::McpUse->value, $metadata['scopes_supported'] ?? []);

        $rest = $this->getJson('/.well-known/oauth-protected-resource/api/v1')->assertOk()->json();
        $this->assertNotContains(Scope::McpUse->value, $rest['scopes_supported'] ?? []);
    }

    public function test_a_client_that_never_names_a_resource_connects_to_the_mcp_endpoint(): void
    {
        $scenario = NativeApiScenario::create();
        $user = User::factory()->create();
        $this->member($scenario->workspace, $user, WorkspaceRole::Sender);

        // The person has one workspace, so the package's own flow (which posts no choice) is
        // bound to it.
        $this->assertOmittedResourceConnection($user, 'mcp:use envelopes:read', 'POST', '/api/v1/mcp');

        $this->assertSame(
            [(int) $scenario->workspace->getKey()],
            DB::table('oauth_access_tokens')->pluck('workspace_id')->map(static fn (mixed $id): int => (int) $id)->unique()->values()->all(),
        );
    }

    public function test_a_rest_connection_reads_its_workspace_and_survives_a_refresh(): void
    {
        $scenario = NativeApiScenario::create();
        $user = User::factory()->create(['name' => 'Synthetic Person']);
        $this->member($scenario->workspace, $user, WorkspaceRole::Admin);

        $tokens = $this->connectAgent($user, $scenario->workspace, 'envelopes:read webhooks:manage', ['resource' => $this->restResource()]);

        $this->getJson('/api/v1/me', self::bearer($tokens['access_token']))
            ->assertOk()
            ->assertJsonPath('credential', null)
            ->assertJsonPath('connection.type', 'oauth')
            ->assertJsonPath('connection.client_id', $tokens['client_id'])
            ->assertJsonPath('connection.client_name', 'Synthetic agent')
            ->assertJsonPath('connection.resource', 'rest')
            ->assertJsonPath('person.name', 'Synthetic Person')
            ->assertJsonPath('role', 'admin')
            ->assertJsonPath('workspace.id', $scenario->workspace->public_id)
            ->assertJsonPath('scopes', ['envelopes:read', 'webhooks:manage']);
        // The daily prune judges a self-registered client by its last use.
        $this->assertNotNull(DB::table('oauth_clients')->where('id', $tokens['client_id'])->value('last_used_at'));

        $this->app['auth']->forgetGuards();
        $refreshed = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
            'resource' => $this->restResource(),
        ], ['Accept' => 'application/json'])->assertOk()->json();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', self::bearer((string) $refreshed['access_token']))
            ->assertOk()
            ->assertJsonPath('workspace.id', $scenario->workspace->public_id);
    }

    public function test_presenting_a_rotated_refresh_token_again_revokes_the_whole_grant(): void
    {
        $scenario = NativeApiScenario::create();
        $user = User::factory()->create();
        $this->member($scenario->workspace, $user, WorkspaceRole::Sender);

        // Through this application's workspace-bound token repositories, on the tables its own
        // migration creates after Passport's.
        $this->assertTrue(Schema::connection(config('passport.connection'))->hasTable('oauth_refresh_token_family_members'));
        $this->assertRefreshTokenReuseRevokesGrant($user, 'mcp:use envelopes:read', 'POST', '/api/v1/mcp');

        $this->assertSame(1, DB::table('oauth_refresh_token_families')->whereNotNull('revoked_at')->count());
        $this->artisan('schedule:list')
            ->expectsOutputToContain('bherila-auth:prune-refresh-token-families')
            ->assertSuccessful();
    }

    // ------------------------------------------------------------------ audience

    public function test_a_token_reaches_only_the_resource_it_was_issued_for(): void
    {
        $scenario = NativeApiScenario::create();
        $user = User::factory()->create();
        $this->member($scenario->workspace, $user, WorkspaceRole::Owner);

        $mcp = $this->connectAgent($user, $scenario->workspace, 'mcp:use envelopes:read');
        $rest = $this->connectAgent($user, $scenario->workspace, 'envelopes:read', ['resource' => $this->restResource()]);

        $this->mcpInitialize('Bearer '.$mcp['access_token'])->assertOk();
        $this->app['auth']->forgetGuards();
        $refused = $this->getJson('/api/v1/me', self::bearer($mcp['access_token']))
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_credential');
        $this->assertStringContainsString(
            'resource_metadata="'.rtrim((string) config('app.url'), '/').'/.well-known/oauth-protected-resource/api/v1"',
            (string) $refused->headers->get('WWW-Authenticate'),
        );

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', self::bearer($rest['access_token']))->assertOk();
        $this->app['auth']->forgetGuards();
        $refusedMcp = $this->mcpInitialize('Bearer '.$rest['access_token'])->assertUnauthorized();
        $this->assertStringContainsString(
            '/.well-known/oauth-protected-resource/api/v1/mcp"',
            (string) $refusedMcp->headers->get('WWW-Authenticate'),
        );
    }

    public function test_service_credentials_still_work_on_both_endpoints_with_the_server_on(): void
    {
        $scenario = NativeApiScenario::create();
        $issued = $scenario->credential([Scope::McpUse, Scope::EnvelopesRead]);

        $this->getJson('/api/v1/me', NativeApiScenario::headers($issued))
            ->assertOk()
            ->assertJsonPath('credential.prefix', $issued->credential->prefix)
            ->assertJsonMissingPath('connection');
        $this->mcpInitialize($issued)->assertOk();
        $this->assertContains('whoami', $this->mcpToolNames($issued));

        // An unknown service credential is still the service-credential refusal, now with a
        // pointer to the metadata a person's client would need.
        $refused = $this->getJson('/api/v1/me', ['Authorization' => 'Bearer esk_live_synthetic_unknown'])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_credential');
        $this->assertStringContainsString('resource_metadata=', (string) $refused->headers->get('WWW-Authenticate'));
    }

    // ------------------------------------------------------------------ one workspace

    public function test_a_token_for_one_workspace_never_reads_another_the_person_belongs_to(): void
    {
        $a = NativeApiScenario::create();
        $b = NativeApiScenario::create();
        $user = User::factory()->create();
        $this->member($a->workspace, $user, WorkspaceRole::Owner);
        $this->member($b->workspace, $user, WorkspaceRole::Owner);

        $ours = WebhookEndpoint::factory()->create(['workspace_id' => $a->workspace->getKey()]);
        $theirs = WebhookEndpoint::factory()->create(['workspace_id' => $b->workspace->getKey()]);

        $tokens = $this->connectAgent($user, $a->workspace, 'webhooks:manage', ['resource' => $this->restResource()]);
        $headers = self::bearer($tokens['access_token']);

        $this->getJson('/api/v1/me', $headers)->assertOk()->assertJsonPath('workspace.id', $a->workspace->public_id);
        $listed = $this->getJson('/api/v1/webhooks/endpoints', $headers)->assertOk();
        $this->assertSame([$ours->public_id], array_column((array) $listed->json('data'), 'id'));
        $this->patchJson('/api/v1/webhooks/endpoints/'.$theirs->public_id, ['description' => 'Synthetic takeover'], $headers)->assertNotFound();
        $this->assertSame('Synthetic endpoint', $theirs->fresh()?->description);
        $this->patchJson('/api/v1/webhooks/endpoints/'.$ours->public_id, ['description' => 'Synthetic rename'], $headers)->assertOk();

        // Nothing the client sends moves it: the binding is read from the token's row.
        $this->getJson('/api/v1/webhooks/endpoints?workspace='.$b->workspace->public_id, $headers + ['X-Workspace' => (string) $b->workspace->public_id])
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    // ------------------------------------------------------------------ the role ceiling

    public function test_an_auditor_connection_reads_and_never_writes_whatever_it_was_granted(): void
    {
        $scenario = NativeApiScenario::create();
        $user = User::factory()->create();
        $this->member($scenario->workspace, $user, WorkspaceRole::Auditor);

        $tokens = $this->connectAgent($user, $scenario->workspace, 'envelopes:read envelopes:write webhooks:manage', ['resource' => $this->restResource()]);
        $headers = self::bearer($tokens['access_token']);

        $this->getJson('/api/v1/me', $headers)->assertOk()->assertJsonPath('scopes', ['envelopes:read']);
        $this->getJson('/api/v1/envelopes', $headers)->assertOk();
        $this->postJson('/api/v1/envelopes', [
            'template_version_id' => $scenario->publishedTemplateVersion()->public_id,
        ], $headers)->assertForbidden();
        $this->getJson('/api/v1/webhooks/endpoints', $headers)->assertForbidden();

        $mcp = $this->connectAgent($user, $scenario->workspace, 'mcp:use envelopes:read envelopes:write');
        $names = $this->mcpToolNames('Bearer '.$mcp['access_token']);
        $this->assertContains('list_envelopes', $names);
        $this->assertNotContains('create_draft_from_template', $names);
    }

    public function test_a_role_change_and_a_removal_take_effect_on_the_next_call(): void
    {
        $scenario = NativeApiScenario::create();
        $owner = User::factory()->create();
        $ownerMembership = $this->member($scenario->workspace, $owner, WorkspaceRole::Owner);
        $user = User::factory()->create();
        $membership = $this->member($scenario->workspace, $user, WorkspaceRole::Admin);

        $tokens = $this->connectAgent($user, $scenario->workspace, 'envelopes:read webhooks:manage', ['resource' => $this->restResource()]);
        $headers = self::bearer($tokens['access_token']);
        $this->getJson('/api/v1/webhooks/endpoints', $headers)->assertOk();

        $members = app(WorkspaceMembers::class);
        $members->changeRole($scenario->workspace, $owner, $membership, WorkspaceRole::Sender);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/webhooks/endpoints', $headers)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', $headers)->assertOk()->assertJsonPath('role', 'sender')->assertJsonPath('scopes', ['envelopes:read']);

        // A token for another workspace the person stays in is not touched by the removal.
        $other = NativeApiScenario::create();
        $this->member($other->workspace, $user, WorkspaceRole::Sender);
        $elsewhere = $this->connectAgent($user, $other->workspace, 'envelopes:read', ['resource' => $this->restResource()]);

        $members->remove($scenario->workspace, $owner, $membership->refresh());
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', $headers)->assertUnauthorized();

        $this->assertSame(0, Passport::token()->newQuery()->where('workspace_id', $scenario->workspace->getKey())->where('revoked', false)->count());
        $this->assertSame(1, DB::table('oauth_refresh_tokens')->where('workspace_id', $scenario->workspace->getKey())->where('revoked', true)->count());
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
            'resource' => $this->restResource(),
        ], ['Accept' => 'application/json'])->assertStatus(400);

        $removed = AuditEvent::query()->where('action', 'identity.member_removed')->sole();
        $this->assertSame(1, $removed->payload['agent_tokens_revoked'] ?? null);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', self::bearer($elsewhere['access_token']))->assertOk()->assertJsonPath('workspace.id', $other->workspace->public_id);
        $this->assertNotNull($ownerMembership->fresh());
    }

    public function test_a_disabled_person_is_refused_at_consent_and_on_every_call(): void
    {
        $scenario = NativeApiScenario::create();
        $user = User::factory()->create();
        $this->member($scenario->workspace, $user, WorkspaceRole::Owner);
        $tokens = $this->connectAgent($user, $scenario->workspace, 'envelopes:read', ['resource' => $this->restResource()]);

        $user->forceFill(['disabled_at' => now()])->save();

        $this->getJson('/api/v1/me', self::bearer($tokens['access_token']))->assertUnauthorized();
    }

    // ------------------------------------------------------------------ consent

    public function test_the_consent_screen_offers_only_the_persons_workspaces_and_refuses_any_other(): void
    {
        $a = NativeApiScenario::create();
        $b = NativeApiScenario::create();
        $stranger = NativeApiScenario::create();
        $user = User::factory()->create();
        $this->member($a->workspace, $user, WorkspaceRole::Sender);
        $this->member($b->workspace, $user, WorkspaceRole::Auditor);

        $clientId = $this->registerAgentClient('mcp:use envelopes:read');

        $page = $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::AGENT_REDIRECT_URI,
            'scope' => 'mcp:use envelopes:read',
            'state' => 'synthetic-state',
            'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'S256',
        ]))->assertOk();
        $page->assertSee((string) $a->workspace->name)->assertSee((string) $b->workspace->name)
            ->assertDontSee((string) $stranger->workspace->public_id)
            ->assertSee('name="workspace"', false);
        $this->assertStringContainsString('http://127.0.0.1:3210', (string) $page->headers->get('Content-Security-Policy'));

        // A workspace the person does not belong to: refused, and no code is issued.
        [$foreign] = $this->approveAgent($user, $clientId, 'mcp:use envelopes:read', (string) $stranger->workspace->public_id);
        $foreign->assertForbidden();

        // Two workspaces and no choice: the person has to pick one.
        [$unchosen] = $this->approveAgent($user, $clientId, 'mcp:use envelopes:read', null);
        $unchosen->assertStatus(422);

        $this->assertSame(0, DB::table('oauth_auth_codes')->count());

        [$chosen] = $this->approveAgent($user, $clientId, 'mcp:use envelopes:read', (string) $b->workspace->public_id);
        $chosen->assertRedirect();
        $this->assertSame((int) $b->workspace->getKey(), (int) DB::table('oauth_auth_codes')->value('workspace_id'));
    }

    public function test_the_consent_step_runs_once_the_session_has_started_and_the_person_is_known(): void
    {
        // A test request is already signed in before any middleware runs, so only the route's
        // own order shows whether the step would see the person in production.
        $router = app('router');

        foreach (['passport.authorizations.authorize', 'passport.authorizations.approve'] as $name) {
            $route = $router->getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $middleware = array_map(static fn (mixed $entry): string => is_string($entry) ? $entry : '', $router->gatherRouteMiddleware($route));

            $session = array_search(StartSession::class, $middleware, true);
            $consent = array_search(PrepareAgentAuthorization::class, $middleware, true);
            $this->assertIsInt($session, $name);
            $this->assertIsInt($consent, $name);
            $this->assertGreaterThan($session, $consent, "{$name}: the consent step runs before the session starts");

            $authenticated = array_search('Illuminate\\Auth\\Middleware\\Authenticate:web', $middleware, true);
            if ($name === 'passport.authorizations.approve') {
                $this->assertIsInt($authenticated, $name);
                $this->assertGreaterThan($authenticated, $consent, $name);
            }
        }

        // Passport registers none of its own routes: no device grant, no management API.
        $this->assertNull($router->getRoutes()->getByName('passport.device'));
        $this->assertNull($router->getRoutes()->getByName('passport.token.refresh'));
        $this->assertNotNull($router->getRoutes()->getByName('passport.token'));
    }

    public function test_a_person_with_no_workspace_or_a_disabled_account_is_not_shown_consent(): void
    {
        $user = User::factory()->create();
        $clientId = $this->registerAgentClient('envelopes:read');
        $query = '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::AGENT_REDIRECT_URI,
            'scope' => 'envelopes:read',
            'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'S256',
        ]);

        $this->actingAs($user)->get($query)->assertForbidden();

        $scenario = NativeApiScenario::create();
        $this->member($scenario->workspace, $user, WorkspaceRole::Owner);
        $user->forceFill(['disabled_at' => now()])->save();

        $this->assertNotSame(200, $this->actingAs($user)->get($query)->getStatusCode());
    }

    // ------------------------------------------------------------------ MCP

    public function test_an_mcp_connection_sends_only_when_its_persons_agent_permissions_allow_it_and_the_audit_names_the_person(): void
    {
        $scenario = NativeApiScenario::create();
        $user = User::factory()->create(['name' => 'Synthetic Sender']);
        $this->member($scenario->workspace, $user, WorkspaceRole::Owner);

        $tokens = $this->connectAgent($user, $scenario->workspace, 'mcp:use envelopes:read envelopes:write templates:read');
        $authorization = 'Bearer '.$tokens['access_token'];

        $this->assertNotContains('cancel_envelope', $this->mcpToolNames($authorization));
        $whoami = $this->mcpCall($authorization, 'whoami');
        $this->assertFalse($whoami['structuredContent']['agents_may_send']);
        $this->assertTrue($whoami['structuredContent']['agents_may_request_send']);

        $draft = $this->mcpCall($authorization, 'create_draft_from_template', [
            'template_version_id' => $scenario->publishedTemplateVersion()->public_id,
            'values' => ['agreement_effective_date' => '2026-07-01'],
        ]);
        $this->assertFalse($draft['isError'], json_encode($draft));
        $id = $draft['structuredContent']['id'];

        $membership = $scenario->workspace->membershipFor($user);
        $this->assertNotNull($membership);
        app(AgentPermissions::class)->setCeilings($scenario->workspace, $user, $membership, null, true);
        $this->assertContains('cancel_envelope', $this->mcpToolNames($authorization));
        $sent = $this->mcpCall($authorization, 'send_envelope', ['envelope' => $id, 'idempotency_key' => 'oauth-send']);
        $this->assertFalse($sent['isError'], json_encode($sent));
        $this->assertSame('sent', $sent['structuredContent']['state']);

        foreach (['integration.native.envelope_created', 'integration.native.envelope_sent'] as $action) {
            $event = AuditEvent::query()->where('action', $action)->sole();
            $this->assertSame('user', $event->actor_type, $action);
            $this->assertSame((string) $user->getKey(), (string) $event->actor_id, $action);
            $this->assertSame('mcp', $event->payload['via'] ?? null, $action);
            $this->assertSame(['id' => $tokens['client_id'], 'name' => 'Synthetic agent'], $event->payload['oauth_client'] ?? null, $action);
        }
    }

    // ------------------------------------------------------------------ idempotency

    public function test_an_idempotent_retry_is_replayed_for_the_connection_and_kept_apart_from_service_credentials(): void
    {
        $scenario = NativeApiScenario::create();
        $user = User::factory()->create();
        $this->member($scenario->workspace, $user, WorkspaceRole::Owner);
        $tokens = $this->connectAgent($user, $scenario->workspace, 'envelopes:read envelopes:write templates:read', ['resource' => $this->restResource()]);
        $body = ['template_version_id' => $scenario->publishedTemplateVersion()->public_id];
        $headers = self::bearer($tokens['access_token']) + ['Idempotency-Key' => 'synthetic-retry'];

        $first = $this->postJson('/api/v1/envelopes', $body, $headers)->assertCreated();
        $this->app['auth']->forgetGuards();
        $second = $this->postJson('/api/v1/envelopes', $body, $headers)->assertCreated();
        $this->assertSame($first->json('id'), $second->json('id'));

        $issued = $scenario->credential([Scope::EnvelopesWrite, Scope::TemplatesRead]);
        $this->app['auth']->forgetGuards();
        $other = $this->postJson('/api/v1/envelopes', $body, NativeApiScenario::headers($issued, ['Idempotency-Key' => 'synthetic-retry']))->assertCreated();
        $this->assertNotSame($first->json('id'), $other->json('id'));

        $created = AuditEvent::query()->where('action', 'integration.native.envelope_created')->where('payload->envelope', $first->json('id'))->sole();
        $this->assertSame('user', $created->actor_type);
        $this->assertArrayNotHasKey('via', $created->payload);
    }
}

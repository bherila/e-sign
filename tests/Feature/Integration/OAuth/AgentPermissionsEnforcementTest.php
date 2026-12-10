<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\OAuth;

use App\Domain\Identity\Agents\AgentPermissions;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Domain\Identity\OAuth\AgentConnection;
use App\Domain\Integration\Mcp\McpToolCatalog;
use App\Domain\Signing\Models\Envelope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\Support\InteractsWithAgentOAuth;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * Per-person agent permissions where agents meet them (issue #249): the consent screen and the
 * token endpoint refuse a person who may not connect agents, turning it off ends their
 * connections and authentication refuses whatever is left, and a person's agent sends, cancels
 * and resends over MCP and REST only while their permissions allow it. Service credentials keep
 * their REST access; only their MCP send tools follow their own flag.
 */
final class AgentPermissionsEnforcementTest extends TestCase
{
    use InteractsWithAgentOAuth;
    use InteractsWithMcp;
    use RefreshDatabase;

    private const MCP_SCOPE = 'mcp:use envelopes:read envelopes:write templates:read';

    private const REST_SCOPE = 'envelopes:read envelopes:write templates:read';

    private const SEND_TOOLS = ['send_envelope', 'cancel_envelope', 'resend_invitation'];

    private NativeApiScenario $scenario;

    private User $owner;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
        $this->owner = User::factory()->create(['name' => 'Example Owner']);
        $this->member($this->scenario->workspace, $this->owner, WorkspaceRole::Owner);
        $this->sender = User::factory()->create(['name' => 'Example Sender']);
        $this->member($this->scenario->workspace, $this->sender, WorkspaceRole::Sender);
    }

    // ------------------------------------------------------------------ connecting

    public function test_the_consent_screen_refuses_a_person_who_may_not_connect_agents(): void
    {
        $this->setCeilings($this->sender, connect: false);
        $clientId = $this->registerAgentClient(self::MCP_SCOPE);

        $this->actingAs($this->sender)->get($this->authorizeUrl($clientId))
            ->assertForbidden()
            ->assertSee('You may not connect agents to any of your workspaces', false);

        // With a second workspace that allows it, the screen shows both and only that one can be chosen.
        $other = NativeApiScenario::create();
        $this->member($other->workspace, $this->sender, WorkspaceRole::Sender);

        $page = $this->actingAs($this->sender)->get($this->authorizeUrl($clientId))->assertOk();
        $page->assertSee($other->workspace->name);
        $page->assertSee('You may not connect agents to this workspace', false);

        $this->actingAs($this->sender)->post('/oauth/authorize', [
            'auth_token' => (string) session('authToken'),
            'workspace' => $this->scenario->workspace->public_id,
        ])->assertForbidden();

        $this->assertSame(0, Passport::authCode()->newQuery()->count());

        // And the one it allows connects.
        $this->connectAgent($this->sender, $other->workspace, self::MCP_SCOPE, clientId: $clientId);
    }

    public function test_a_person_who_may_not_connect_is_issued_no_token_even_for_a_code_already_given(): void
    {
        $clientId = $this->registerAgentClient(self::MCP_SCOPE);
        [$approval, $verifier] = $this->approveAgent($this->sender, $clientId, self::MCP_SCOPE, $this->scenario->workspace->public_id);
        parse_str((string) parse_url((string) $approval->headers->get('Location'), PHP_URL_QUERY), $query);

        // Changed underneath, without the revocation a change through AgentPermissions makes:
        // the token endpoint still refuses.
        WorkspaceMembership::query()->where('user_id', $this->sender->getKey())->update(['agent_connect_choice' => false]);

        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::AGENT_REDIRECT_URI,
            'code' => $query['code'],
            'code_verifier' => $verifier,
        ], ['Accept' => 'application/json'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertSame(0, Passport::token()->newQuery()->count());
    }

    public function test_turning_connect_off_ends_the_persons_connections_and_their_tokens_stop_working(): void
    {
        $tokens = $this->connectAgent($this->sender, $this->scenario->workspace, self::MCP_SCOPE);
        $rest = $this->connectAgent($this->sender, $this->scenario->workspace, self::REST_SCOPE, ['resource' => $this->restResource()]);
        $owners = $this->connectAgent($this->owner, $this->scenario->workspace, self::MCP_SCOPE);
        // The same person's connection to another workspace is not this one's business.
        $other = NativeApiScenario::create();
        $this->member($other->workspace, $this->sender, WorkspaceRole::Sender);
        $elsewhere = $this->connectAgent($this->sender, $other->workspace, self::REST_SCOPE, ['resource' => $this->restResource()]);

        $this->setCeilings($this->sender, connect: false);

        $this->assertSame(2, AgentConnection::query()->where('workspace_id', $this->scenario->workspace->getKey())->where('user_id', $this->sender->getKey())->whereNotNull('disconnected_at')->count());
        $this->assertSame(0, Passport::token()->newQuery()->where('workspace_id', $this->scenario->workspace->getKey())->where('user_id', $this->sender->getKey())->where('revoked', false)->count());

        $this->mcp('Bearer '.$tokens['access_token'], 'tools/list')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', self::bearer($rest['access_token']))->assertUnauthorized();
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
        ], ['Accept' => 'application/json'])->assertStatus(400);

        $event = AuditEvent::query()->where('action', AgentPermissions::MEMBER_ACTION)->sole();
        $this->assertSame(2, $event->payload['agent_connections_disconnected']);
        $this->assertSame(2, $event->payload['access_tokens_revoked']);

        // Nobody else's agent is touched.
        $this->app['auth']->forgetGuards();
        $this->mcp('Bearer '.$owners['access_token'], 'tools/list')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', self::bearer($elsewhere['access_token']))->assertOk();

        // Allowed again, nothing comes back by itself; consenting again connects.
        $this->setCeilings($this->sender, connect: true);
        $this->app['auth']->forgetGuards();
        $this->mcp('Bearer '.$tokens['access_token'], 'tools/list')->assertUnauthorized();
        $again = $this->connectAgent($this->sender, $this->scenario->workspace, self::MCP_SCOPE, clientId: $tokens['client_id']);
        $this->mcp('Bearer '.$again['access_token'], 'tools/list')->assertOk();
    }

    public function test_a_person_turning_their_own_connect_off_ends_their_connections_too(): void
    {
        $tokens = $this->connectAgent($this->sender, $this->scenario->workspace, self::MCP_SCOPE);

        $this->actingAs($this->sender)
            ->putJson('/workspaces/'.$this->scenario->workspace->public_id.'/agents/permissions', ['may_connect' => false])
            ->assertOk()
            ->assertJsonPath('me.permissions.mayConnect', false)
            ->assertJsonCount(0, 'connections');

        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->mcp('Bearer '.$tokens['access_token'], 'tools/list')->assertUnauthorized();
        $this->assertTrue(AuditEvent::query()->where('action', AgentPermissions::MEMBER_ACTION)->sole()->payload['own']);
    }

    public function test_authentication_refuses_a_token_whose_person_may_no_longer_connect_agents(): void
    {
        $tokens = $this->connectAgent($this->sender, $this->scenario->workspace, self::REST_SCOPE, ['resource' => $this->restResource()]);
        $this->getJson('/api/v1/me', self::bearer($tokens['access_token']))->assertOk();

        // Defence in depth: the token itself is still unrevoked.
        WorkspaceMembership::query()->where('user_id', $this->sender->getKey())->update(['agent_connect_ceiling' => false]);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me', self::bearer($tokens['access_token']))
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_credential');
    }

    // ------------------------------------------------------------------ sending over MCP

    public function test_a_persons_mcp_send_tools_follow_their_own_agent_permissions(): void
    {
        $authorization = 'Bearer '.$this->connectAgent($this->sender, $this->scenario->workspace, self::MCP_SCOPE)['access_token'];

        // send_envelope stays: it asks a person to approve instead (issue #252). Cancel and resend go.
        $this->assertSame(['send_envelope'], array_values(array_intersect(self::SEND_TOOLS, $this->mcpToolNames($authorization))));
        $whoami = $this->mcpCall($authorization, 'whoami')['structuredContent'];
        $this->assertFalse($whoami['agents_may_send']);
        $this->assertTrue($whoami['agents_may_request_send']);
        $refused = $this->mcpToolError($this->mcpCall($authorization, 'cancel_envelope', ['envelope' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'reason' => 'Synthetic', 'idempotency_key' => 'k']));
        $this->assertSame('agent_send_disabled', $refused['code']);

        $this->setCeilings($this->sender, send: true);
        $this->assertSame(self::SEND_TOOLS, array_values(array_intersect($this->mcpToolNames($authorization), self::SEND_TOOLS)));
        $whoami = $this->mcpCall($authorization, 'whoami')['structuredContent'];
        $this->assertTrue($whoami['agents_may_send']);
        $this->assertFalse($whoami['agents_may_request_send']);

        // Their own choice turns it off for them, and only for them.
        $owner = 'Bearer '.$this->connectAgent($this->owner, $this->scenario->workspace, self::MCP_SCOPE)['access_token'];
        $this->setCeilings($this->owner, send: true);
        $this->actingAs($this->sender)
            ->putJson('/workspaces/'.$this->scenario->workspace->public_id.'/agents/permissions', ['may_send' => false])
            ->assertOk();
        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->assertFalse($this->mcpCall($authorization, 'whoami')['structuredContent']['agents_may_send']);
        $this->app['auth']->forgetGuards();
        $this->assertTrue($this->mcpCall($owner, 'whoami')['structuredContent']['agents_may_send']);
        $this->app['auth']->forgetGuards();
        $this->assertStringNotContainsString('cancel_envelope,', (string) $this->mcpInitialize($authorization)->json('result.instructions'));
    }

    public function test_a_service_credentials_mcp_send_tools_follow_its_own_flag(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead, Scope::EnvelopesWrite]);
        // Every member's agents may send: that says nothing about the credential.
        $this->setCeilings($this->owner, send: true);

        $this->assertSame(['send_envelope'], array_values(array_intersect(self::SEND_TOOLS, $this->mcpToolNames($credential))));
        $this->assertTrue($this->mcpCall($credential, 'whoami')['structuredContent']['agents_may_request_send']);

        $this->actingAs($this->owner)
            ->putJson('/workspaces/'.$this->scenario->workspace->public_id.'/agents/credentials/'.$credential->credential->prefix.'/send', ['may_send' => true])
            ->assertOk();
        $this->app['auth']->forgetGuards();
        auth()->logout();

        $this->assertSame(self::SEND_TOOLS, array_values(array_intersect($this->mcpToolNames($credential), self::SEND_TOOLS)));
        $this->assertTrue($this->mcpCall($credential, 'whoami')['structuredContent']['agents_may_send']);
    }

    // ------------------------------------------------------------------ sending over REST

    public function test_rest_refuses_cancel_and_resend_to_a_persons_agent_that_may_not_send_before_anything_runs(): void
    {
        $tokens = $this->connectAgent($this->sender, $this->scenario->workspace, self::REST_SCOPE, ['resource' => $this->restResource()]);
        $headers = self::bearer($tokens['access_token']);
        $draft = $this->draft($headers);
        $recipient = $this->scenario->signing->recipient(Envelope::query()->where('public_id', $draft)->sole(), 'buyer');

        // Sending is asked for instead (issue #252, SendRequestTest); cancel and resend stay refused.
        $calls = [
            ['/api/v1/envelopes/'.$draft.'/cancel', ['reason' => 'Synthetic withdrawal']],
            ['/api/v1/envelopes/'.$draft.'/recipients/'.$recipient->public_id.'/resend', []],
        ];

        foreach ($calls as [$url, $body]) {
            $this->app['auth']->forgetGuards();
            $this->postJson($url, $body, $headers + ['Idempotency-Key' => 'refused-'.md5($url)])
                ->assertForbidden()
                ->assertJsonPath('error.code', 'agent_send_disabled');
        }

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/envelopes/'.$draft, $headers)->assertOk()->assertJsonPath('state', 'draft');

        // Allowed, the same request with the same key runs: the refusal was not stored against it.
        $this->setCeilings($this->sender, send: true);
        $this->app['auth']->forgetGuards();
        $this->postJson($calls[0][0], $calls[0][1], $headers + ['Idempotency-Key' => 'refused-'.md5($calls[0][0])])
            ->assertOk()
            ->assertJsonPath('state', 'cancelled');
    }

    public function test_rest_names_the_missing_scope_first_and_leaves_service_credentials_to_their_scopes(): void
    {
        $reader = $this->connectAgent($this->sender, $this->scenario->workspace, 'envelopes:read', ['resource' => $this->restResource()]);
        $this->postJson('/api/v1/envelopes/01ARZ3NDEKTSV4RRFFQ69G5FAV/send', [], self::bearer($reader['access_token']))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');

        // A service credential is an integration, not a person: its flag is off and it sends over REST.
        $issued = $this->scenario->credential([Scope::EnvelopesRead, Scope::EnvelopesWrite, Scope::TemplatesRead]);
        $this->assertFalse((bool) $issued->credential->refresh()->mcp_may_send);
        $this->app['auth']->forgetGuards();
        $draft = $this->draft(NativeApiScenario::headers($issued));
        $this->postJson('/api/v1/envelopes/'.$draft.'/send', [], NativeApiScenario::headers($issued, ['Idempotency-Key' => 'integration-send']))
            ->assertOk()
            ->assertJsonPath('state', 'sent');
    }

    public function test_the_refused_rest_routes_are_the_catalogs_send_operations(): void
    {
        $routes = array_map(
            static fn ($operation): ?string => $operation->rest?->routeName,
            app(McpToolCatalog::class)->sendOperations(),
        );

        sort($routes);
        $this->assertSame(['api.v1.envelopes.cancel', 'api.v1.envelopes.recipients.resend', 'api.v1.envelopes.send'], $routes);

        foreach ($routes as $name) {
            $this->assertNotNull(Route::getRoutes()->getByName((string) $name), $name);
        }
    }

    private function setCeilings(User $person, ?bool $connect = null, ?bool $send = null): void
    {
        $workspace = $this->scenario->workspace;
        $membership = WorkspaceMembership::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $person->getKey())
            ->sole();

        app(AgentPermissions::class)->setCeilings(Workspace::query()->findOrFail($workspace->getKey()), $this->owner, $membership, $connect, $send);
    }

    /**
     * A draft from the scenario's template, ready to send.
     *
     * @param  array<string, string>  $headers
     */
    private function draft(array $headers): string
    {
        $id = (string) $this->postJson('/api/v1/envelopes', [
            'template_version_id' => $this->scenario->publishedTemplateVersion()->public_id,
            'values' => ['agreement_effective_date' => '2026-07-01'],
        ], $headers)->assertCreated()->json('id');

        $this->app['auth']->forgetGuards();

        return $id;
    }

    private function authorizeUrl(string $clientId): string
    {
        return '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::AGENT_REDIRECT_URI,
            'scope' => self::MCP_SCOPE,
            'state' => 'synthetic-state',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
    }
}

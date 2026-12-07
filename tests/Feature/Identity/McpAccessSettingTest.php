<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Domain\Identity\Agents\McpAccessSetting;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\DocumentWorkspace;
use Tests\Support\InteractsWithAgentOAuth;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * "MCP access", a workspace's own MCP kill switch (issue #243): on for every workspace until an
 * owner or administrator turns it off, audited, and while it is off the MCP endpoint answers that
 * workspace's agents exactly as it answers an address that does not exist, whatever the
 * credential or connection, while the REST API and every other workspace carry on.
 */
final class McpAccessSettingTest extends TestCase
{
    use InteractsWithAgentOAuth;
    use InteractsWithMcp;
    use RefreshDatabase;

    protected array $envOverrides = ['OAUTH_SERVER_ENABLED' => 'true'];

    private Workspace $workspace;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::factory()->create(['name' => 'Synthetic Workspace']);
        $this->owner = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Owner);
    }

    public function test_it_is_on_by_default_and_the_settings_page_says_so(): void
    {
        $this->assertTrue($this->workspace->refresh()->mcp_enabled);
        $this->assertTrue(app(McpAccessSetting::class)->allows($this->workspace));

        $this->actingAs($this->owner)->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('agents.mcpEnabled', true)
            ->assertJsonPath('urls.mcpAccess', url($this->url('/mcp')))
            ->assertJsonPath('urls.connectedAgents', url('/workspaces/'.$this->workspace->public_id.'/agents'));
    }

    public function test_an_unknown_workspace_is_never_allowed(): void
    {
        $this->assertFalse(app(McpAccessSetting::class)->allows(PHP_INT_MAX));
    }

    public function test_an_owner_turns_it_off_and_on_and_each_change_is_audited(): void
    {
        $this->actingAs($this->owner)->putJson($this->url('/mcp'), ['mcp_enabled' => false])
            ->assertOk()
            ->assertJsonPath('agents.mcpEnabled', false);

        $this->assertFalse($this->workspace->refresh()->mcp_enabled);

        // Saving the value it already has changes nothing and records nothing.
        $this->actingAs($this->owner)->putJson($this->url('/mcp'), ['mcp_enabled' => false])->assertOk();

        $this->actingAs($this->owner)->putJson($this->url('/mcp'), ['mcp_enabled' => true])
            ->assertOk()
            ->assertJsonPath('agents.mcpEnabled', true);

        $changes = AuditEvent::query()->where('action', McpAccessSetting::AUDIT_ACTION)->orderBy('id')->get();

        $this->assertCount(2, $changes);
        $this->assertEquals(['workspace' => $this->workspace->public_id, 'from' => true, 'to' => false], $changes[0]->payload);
        $this->assertEquals(['workspace' => $this->workspace->public_id, 'from' => false, 'to' => true], $changes[1]->payload);
        $this->assertSame('user', $changes[0]->actor_type);
        $this->assertSame((string) $this->owner->getKey(), $changes[0]->actor_id);
    }

    public function test_an_administrator_may_change_it_and_nobody_else_may(): void
    {
        $admin = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Admin);
        $sender = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Sender);

        $this->actingAs($sender)->putJson($this->url('/mcp'), ['mcp_enabled' => false])->assertForbidden();
        $this->actingAs(User::factory()->create())->putJson($this->url('/mcp'), ['mcp_enabled' => false])->assertNotFound();
        $this->assertTrue($this->workspace->refresh()->mcp_enabled);

        $this->actingAs($admin)->putJson($this->url('/mcp'), ['mcp_enabled' => false])->assertOk();
        $this->assertFalse($this->workspace->refresh()->mcp_enabled);

        auth()->logout();
        $this->putJson($this->url('/mcp'), ['mcp_enabled' => true])->assertUnauthorized();
        $this->assertFalse($this->workspace->refresh()->mcp_enabled);
    }

    public function test_the_value_must_be_a_boolean(): void
    {
        $this->actingAs($this->owner)->putJson($this->url('/mcp'), [])->assertUnprocessable()->assertJsonValidationErrors('mcp_enabled');
        $this->actingAs($this->owner)->putJson($this->url('/mcp'), ['mcp_enabled' => 'please'])->assertUnprocessable();

        $this->assertTrue($this->workspace->refresh()->mcp_enabled);
        $this->assertSame(0, AuditEvent::query()->where('action', McpAccessSetting::AUDIT_ACTION)->count());
    }

    public function test_switched_off_the_endpoint_is_a_404_for_the_workspaces_agents_and_nobody_elses(): void
    {
        $this->useAgentOAuthKeys();
        $scenario = NativeApiScenario::create();
        $workspace = $scenario->workspace;
        $person = User::factory()->create();
        $this->member($workspace, $person, WorkspaceRole::Owner);

        $credential = $scenario->credential([Scope::McpUse, Scope::EnvelopesRead]);
        $connection = $this->connectAgent($person, $workspace, 'mcp:use envelopes:read');
        $other = NativeApiScenario::create();
        $otherCredential = $other->credential([Scope::McpUse, Scope::EnvelopesRead]);

        app(McpAccessSetting::class)->change($workspace, $person, false);
        $this->app['auth']->forgetGuards();

        foreach (['Bearer '.$credential->secret, 'Bearer '.$connection['access_token']] as $authorization) {
            // Exactly what the instance switch and a missing address answer: nothing to say the
            // endpoint is there, and no tool is listed or run.
            $this->mcpInitialize($authorization)->assertNotFound()->assertJsonPath('error.code', 'not_found');
            $this->mcp($authorization, 'tools/list')->assertNotFound()->assertJsonMissingPath('result');
            $this->mcp($authorization, 'tools/call', ['name' => 'whoami', 'arguments' => new \stdClass])
                ->assertNotFound()
                ->assertJsonMissingPath('result');
            $this->app['auth']->forgetGuards();
        }

        // The REST API is not this switch's.
        $this->getJson('/api/v1/envelopes', NativeApiScenario::headers($credential))->assertOk();

        // Another workspace's agents carry on.
        $this->assertSame('whoami', $this->mcpToolNames($otherCredential)[0]);

        // Nothing was revoked: turned back on, the same credential and connection work again.
        app(McpAccessSetting::class)->change($workspace, $person, true);
        $this->mcpInitialize($credential)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->mcpInitialize('Bearer '.$connection['access_token'])->assertOk();
    }

    private function url(string $suffix = ''): string
    {
        return '/workspaces/'.$this->workspace->public_id.'/settings'.$suffix;
    }
}

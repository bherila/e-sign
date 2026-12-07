<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Domain\Identity\Agents\AgentSendSetting;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\DocumentWorkspace;
use Tests\TestCase;

/**
 * "Agents may send envelopes": off for every workspace until an owner or administrator turns it
 * on in the workspace settings, and every change is audited with who made it and what it was.
 */
final class AgentSendSettingTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::factory()->create(['name' => 'Synthetic Workspace']);
        $this->owner = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Owner);
    }

    public function test_it_is_off_by_default_and_the_settings_page_says_so(): void
    {
        $this->assertFalse($this->workspace->refresh()->agents_may_send);
        $this->assertFalse(app(AgentSendSetting::class)->allows($this->workspace));

        $this->actingAs($this->owner)->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('agents.maySend', false)
            ->assertJsonPath('urls.agents', url($this->url('/agents')));
    }

    public function test_an_owner_turns_it_on_and_off_and_each_change_is_audited(): void
    {
        $this->actingAs($this->owner)->putJson($this->url('/agents'), ['agents_may_send' => true])
            ->assertOk()
            ->assertJsonPath('agents.maySend', true);

        $this->assertTrue($this->workspace->refresh()->agents_may_send);

        // Saving the value it already has changes nothing and records nothing.
        $this->actingAs($this->owner)->putJson($this->url('/agents'), ['agents_may_send' => true])->assertOk();

        $this->actingAs($this->owner)->putJson($this->url('/agents'), ['agents_may_send' => false])
            ->assertOk()
            ->assertJsonPath('agents.maySend', false);

        $changes = AuditEvent::query()->where('action', AgentSendSetting::AUDIT_ACTION)->orderBy('id')->get();

        $this->assertCount(2, $changes);
        // Equal, not identical: MySQL's JSON column stores an object's keys in its own order.
        $this->assertEquals(['workspace' => $this->workspace->public_id, 'from' => false, 'to' => true], $changes[0]->payload);
        $this->assertEquals(['workspace' => $this->workspace->public_id, 'from' => true, 'to' => false], $changes[1]->payload);
        $this->assertFalse($changes[0]->payload['from']);
        $this->assertTrue($changes[0]->payload['to']);
        $this->assertSame('user', $changes[0]->actor_type);
        $this->assertSame((string) $this->owner->getKey(), $changes[0]->actor_id);
    }

    public function test_an_administrator_may_change_it_and_nobody_else_may(): void
    {
        $admin = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Admin);
        $sender = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Sender);

        $this->actingAs($sender)->putJson($this->url('/agents'), ['agents_may_send' => true])->assertForbidden();
        $this->actingAs(User::factory()->create())->putJson($this->url('/agents'), ['agents_may_send' => true])->assertNotFound();
        $this->assertFalse($this->workspace->refresh()->agents_may_send);

        $this->actingAs($admin)->putJson($this->url('/agents'), ['agents_may_send' => true])->assertOk();
        $this->assertTrue($this->workspace->refresh()->agents_may_send);

        auth()->logout();
        $this->putJson($this->url('/agents'), ['agents_may_send' => false])->assertUnauthorized();
        $this->assertTrue($this->workspace->refresh()->agents_may_send);
    }

    public function test_the_value_must_be_a_boolean(): void
    {
        $this->actingAs($this->owner)->putJson($this->url('/agents'), [])->assertUnprocessable()->assertJsonValidationErrors('agents_may_send');
        $this->actingAs($this->owner)->putJson($this->url('/agents'), ['agents_may_send' => 'please'])->assertUnprocessable();

        $this->assertFalse($this->workspace->refresh()->agents_may_send);
        $this->assertSame(0, AuditEvent::query()->where('action', AgentSendSetting::AUDIT_ACTION)->count());
    }

    private function url(string $suffix = ''): string
    {
        return '/workspaces/'.$this->workspace->public_id.'/settings'.$suffix;
    }
}

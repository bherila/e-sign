<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Domain\Identity\Agents\AgentPermissions;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Identity\Credentials\ServiceCredentialIssuer;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Domain\Identity\Services\WorkspaceMembers;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\DocumentWorkspace;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * Per-person agent permissions and the per-credential "may send" (issue #249,
 * docs/operations/workspace-settings.md "Agent permissions"): the defaults, who may change what,
 * that a person's own choice never reaches above the ceiling, that every change is audited, and
 * that the migration keeps what a workspace allowed before.
 */
final class AgentPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private User $owner;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::factory()->create(['name' => 'Synthetic Workspace']);
        $this->owner = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Owner);
        $this->sender = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Sender);
    }

    // ------------------------------------------------------------------ defaults

    public function test_a_new_member_may_connect_agents_and_their_agents_may_not_send(): void
    {
        [, $token] = app(WorkspaceMembers::class)->invite($this->workspace, $this->owner, WorkspaceRole::Sender);
        $joiner = User::factory()->create();
        $joined = app(WorkspaceMembers::class)->redeem($token, $joiner);

        foreach ([$joined->fresh(), $this->membership($this->sender)] as $membership) {
            $this->assertNotNull($membership);
            $permissions = $membership->agentPermissions();
            $this->assertTrue($permissions->connectCeiling);
            $this->assertTrue($permissions->connectChoice);
            $this->assertFalse($permissions->sendCeiling);
            $this->assertTrue($permissions->sendChoice);
            $this->assertTrue($permissions->mayConnect());
            $this->assertFalse($permissions->maySend());
        }

        // The schema's defaults, for a row written without the model.
        $bare = User::factory()->create();
        DB::table('workspace_memberships')->insert([
            'workspace_id' => $this->workspace->getKey(),
            'user_id' => $bare->getKey(),
            'role' => WorkspaceRole::Auditor->value,
            'public_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAW',
        ]);
        $this->assertSame(
            ['connectCeiling' => true, 'connectChoice' => true, 'sendCeiling' => false, 'sendChoice' => true, 'mayConnect' => true, 'maySend' => false],
            $this->membership($bare)->agentPermissions()->toArray(),
        );
    }

    // ------------------------------------------------------------------ ceilings

    public function test_owners_and_administrators_set_any_members_ceilings_and_each_change_is_audited(): void
    {
        $this->actingAs($this->owner)
            ->putJson($this->ceilingUrl($this->sender), ['send_ceiling' => true])
            ->assertOk()
            ->assertJsonPath('members.'.$this->rowIndex($this->sender).'.agentPermissions.sendCeiling', true)
            ->assertJsonPath('members.'.$this->rowIndex($this->sender).'.agentPermissions.maySend', true);

        $event = AuditEvent::query()->where('action', AgentPermissions::MEMBER_ACTION)->sole();
        $this->assertSame('user', $event->actor_type);
        $this->assertSame((string) $this->owner->getKey(), (string) $event->actor_id);
        $this->assertSame($this->membership($this->sender)->public_id, $event->payload['member']);
        $this->assertSame((int) $this->sender->getKey(), (int) $event->payload['user_id']);
        $this->assertFalse($event->payload['own']);
        $this->assertEquals(['connect_ceiling' => true, 'connect_choice' => true, 'send_ceiling' => false, 'send_choice' => true], $event->payload['from']);
        $this->assertEquals(['connect_ceiling' => true, 'connect_choice' => true, 'send_ceiling' => true, 'send_choice' => true], $event->payload['to']);

        // An administrator may too, for anyone but an owner: an owner's membership is an owner's to change.
        $admin = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Admin);
        $this->actingAs($admin)->putJson($this->ceilingUrl($this->sender), ['connect_ceiling' => false, 'send_ceiling' => false])->assertOk();
        $this->assertFalse($this->membership($this->sender)->agentPermissions()->mayConnect());
        $this->assertFalse($this->membership($this->sender)->agentPermissions()->maySend());

        $this->actingAs($admin)->putJson($this->ceilingUrl($this->owner), ['connect_ceiling' => false])
            ->assertForbidden()
            ->assertJsonPath('code', 'owner_only');
        $this->assertTrue($this->membership($this->owner)->agentPermissions()->mayConnect());

        $this->actingAs($this->owner)->putJson($this->ceilingUrl($this->owner), ['send_ceiling' => true])->assertOk();
        $this->assertTrue($this->membership($this->owner)->agentPermissions()->maySend());

        // A change that changes nothing writes nothing.
        $this->actingAs($this->owner)->putJson($this->ceilingUrl($this->owner), ['send_ceiling' => true])->assertOk();
        $this->assertSame(3, AuditEvent::query()->where('action', AgentPermissions::MEMBER_ACTION)->count());
    }

    public function test_nobody_else_sets_ceilings_and_a_request_must_name_one(): void
    {
        $auditor = DocumentWorkspace::memberOf($this->workspace, WorkspaceRole::Auditor);

        $this->actingAs($this->sender)->putJson($this->ceilingUrl($this->sender), ['send_ceiling' => true])->assertForbidden();
        $this->actingAs($auditor)->putJson($this->ceilingUrl($this->sender), ['connect_ceiling' => false])->assertForbidden();

        // Another workspace's member is not there to find.
        $elsewhere = Workspace::factory()->create();
        $stranger = DocumentWorkspace::memberOf($elsewhere, WorkspaceRole::Sender);
        $this->actingAs($this->owner)->putJson($this->ceilingUrl($stranger, $this->workspace), ['send_ceiling' => true])->assertNotFound();

        $this->actingAs($this->owner)->putJson($this->ceilingUrl($this->sender), [])->assertUnprocessable();
        $this->actingAs($this->owner)->putJson($this->ceilingUrl($this->sender), ['send_ceiling' => 'sometimes'])->assertUnprocessable();

        $this->assertFalse($this->membership($this->sender)->agentPermissions()->sendCeiling);
        $this->assertTrue($this->membership($stranger, $elsewhere)->agentPermissions()->connectCeiling);
        $this->assertSame(0, AuditEvent::query()->where('action', AgentPermissions::MEMBER_ACTION)->count());

        // The service checks it too, under its own lock, whoever calls it.
        $this->expectExceptionMessage('Only an owner or an administrator');
        app(AgentPermissions::class)->setCeilings($this->workspace, $this->sender, $this->membership($this->sender), null, true);
    }

    // ------------------------------------------------------------------ own choices

    public function test_a_person_turns_their_own_permissions_down_and_back_up_but_never_above_the_ceiling(): void
    {
        $url = '/workspaces/'.$this->workspace->public_id.'/agents/permissions';

        // Send is not allowed for them, so they cannot turn it on.
        $this->actingAs($this->sender)->putJson($url, ['may_send' => true])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'above_ceiling');

        $this->actingAs($this->owner)->putJson($this->ceilingUrl($this->sender), ['send_ceiling' => true])->assertOk();

        $this->actingAs($this->sender)->putJson($url, ['may_send' => false])
            ->assertOk()
            ->assertJsonPath('me.permissions.sendCeiling', true)
            ->assertJsonPath('me.permissions.sendChoice', false)
            ->assertJsonPath('me.permissions.maySend', false);

        $this->actingAs($this->sender)->putJson($url, ['may_send' => true])
            ->assertOk()
            ->assertJsonPath('me.permissions.maySend', true);

        $own = AuditEvent::query()->where('action', AgentPermissions::MEMBER_ACTION)->where('actor_id', (string) $this->sender->getKey())->orderBy('id')->get();
        $this->assertCount(2, $own);
        $this->assertTrue($own[0]->payload['own']);
        $this->assertFalse($own[0]->payload['to']['send_choice']);
        $this->assertTrue($own[1]->payload['to']['send_choice']);

        // A ceiling turned off wins over a choice left on.
        $this->actingAs($this->owner)->putJson($this->ceilingUrl($this->sender), ['send_ceiling' => false])->assertOk();
        $this->assertFalse($this->membership($this->sender)->agentPermissions()->maySend());
        $this->assertTrue($this->membership($this->sender)->agentPermissions()->sendChoice);

        // Their own choice is theirs: it is not on the members page's endpoint, and theirs names nobody else.
        $this->actingAs($this->owner)->putJson($this->ceilingUrl($this->sender), ['send_choice' => false])->assertUnprocessable();
        $this->actingAs($this->sender)->putJson($url, ['may_connect' => false])->assertOk();
        $this->assertTrue($this->membership($this->owner)->agentPermissions()->connectChoice);
        $this->assertFalse($this->membership($this->sender)->agentPermissions()->connectChoice);

        $this->actingAs($this->sender)->putJson($url, [])->assertUnprocessable();
    }

    // ------------------------------------------------------------------ service credentials

    public function test_owners_and_administrators_decide_whether_each_mcp_credential_may_send(): void
    {
        $scenario = NativeApiScenario::create();
        $owner = DocumentWorkspace::memberOf($scenario->workspace, WorkspaceRole::Owner);
        $sender = DocumentWorkspace::memberOf($scenario->workspace, WorkspaceRole::Sender);
        $agent = $scenario->credential([Scope::McpUse, Scope::EnvelopesWrite], label: 'Synthetic agent');
        $plain = $scenario->credential([Scope::EnvelopesWrite], label: 'Plain integration');
        $url = fn (ServiceCredential $credential): string => '/workspaces/'.$scenario->workspace->public_id.'/agents/credentials/'.$credential->prefix.'/send';

        $this->assertFalse((bool) $agent->credential->refresh()->mcp_may_send, 'off by default');

        $this->actingAs($sender)->putJson($url($agent->credential), ['may_send' => true])->assertForbidden();
        $this->actingAs($owner)->putJson($url($plain->credential), ['may_send' => true])->assertNotFound();
        $this->actingAs($owner)->putJson($url($agent->credential), [])->assertUnprocessable();

        $this->actingAs($owner)->putJson($url($agent->credential), ['may_send' => true])
            ->assertOk()
            ->assertJsonPath('credentials.0.prefix', $agent->credential->prefix)
            ->assertJsonPath('credentials.0.maySend', true);
        $this->assertTrue((bool) $agent->credential->refresh()->mcp_may_send);

        $event = AuditEvent::query()->where('action', AgentPermissions::CREDENTIAL_ACTION)->sole();
        $this->assertSame((string) $owner->getKey(), (string) $event->actor_id);
        $this->assertSame($agent->credential->prefix, $event->payload['credential_prefix']);
        $this->assertFalse($event->payload['from']);
        $this->assertTrue($event->payload['to']);

        // The same integration under a new secret keeps what it was allowed.
        $rotated = app(ServiceCredentialIssuer::class)->rotate($agent->credential, AuditActor::system('tests'));
        $this->assertTrue((bool) $rotated->credential->refresh()->mcp_may_send);
        $this->assertFalse((bool) $plain->credential->refresh()->mcp_may_send);
    }

    // ------------------------------------------------------------------ migration

    public function test_the_migration_keeps_sending_where_the_workspace_allowed_it(): void
    {
        $allowed = NativeApiScenario::create();
        $allowedMember = DocumentWorkspace::memberOf($allowed->workspace, WorkspaceRole::Sender);
        $allowedCredential = $allowed->credential([Scope::McpUse, Scope::EnvelopesWrite]);
        $off = NativeApiScenario::create();
        $offMember = DocumentWorkspace::memberOf($off->workspace, WorkspaceRole::Sender);
        $offCredential = $off->credential([Scope::McpUse, Scope::EnvelopesWrite]);

        // As the release before: no per-person permissions yet, one workspace switched on. The
        // switch's column is gone since, so it is put back first, as rolling back would.
        $drop = require database_path('migrations/2026_12_19_000001_drop_agents_may_send_from_workspaces.php');
        $drop->down();
        $migration = require database_path('migrations/2026_12_16_000001_move_agent_permissions_to_memberships_and_credentials.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('workspace_memberships', 'agent_send_ceiling'));
        $this->assertFalse(Schema::hasColumn('service_credentials', 'mcp_may_send'));
        DB::table('workspaces')->where('id', $allowed->workspace->getKey())->update(['agents_may_send' => true]);

        $migration->up();

        $row = static fn (User $user, Workspace $workspace): object => DB::table('workspace_memberships')
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $user->getKey())
            ->sole();

        $this->assertTrue((bool) $row($allowedMember, $allowed->workspace)->agent_send_ceiling);
        $this->assertTrue((bool) DB::table('service_credentials')->where('id', $allowedCredential->credential->getKey())->value('mcp_may_send'));
        $this->assertFalse((bool) $row($offMember, $off->workspace)->agent_send_ceiling);
        $this->assertFalse((bool) DB::table('service_credentials')->where('id', $offCredential->credential->getKey())->value('mcp_may_send'));

        foreach ([$row($allowedMember, $allowed->workspace), $row($offMember, $off->workspace)] as $membership) {
            $this->assertTrue((bool) $membership->agent_connect_ceiling);
            $this->assertTrue((bool) $membership->agent_connect_choice);
            $this->assertTrue((bool) $membership->agent_send_choice);
        }

        // The move leaves the old column for the next release to drop, which then drops it.
        $this->assertTrue(Schema::hasColumn('workspaces', 'agents_may_send'));
        $drop->up();
        $this->assertFalse(Schema::hasColumn('workspaces', 'agents_may_send'));
        $this->assertTrue((bool) $row($allowedMember, $allowed->workspace)->agent_send_ceiling);
    }

    public function test_the_workspace_wide_switch_is_gone(): void
    {
        $this->assertFalse(Schema::hasColumn('workspaces', 'agents_may_send'));
    }

    private function membership(User $user, ?Workspace $workspace = null): WorkspaceMembership
    {
        return WorkspaceMembership::query()
            ->where('workspace_id', ($workspace ?? $this->workspace)->getKey())
            ->where('user_id', $user->getKey())
            ->sole();
    }

    private function ceilingUrl(User $member, ?Workspace $in = null): string
    {
        $membership = WorkspaceMembership::query()->where('user_id', $member->getKey())->firstOrFail();

        return '/workspaces/'.($in ?? $this->workspace)->public_id.'/members/'.$membership->public_id.'/agent-permissions';
    }

    /** Where the member's row is in the members page's list. */
    private function rowIndex(User $member): int
    {
        $ids = collect(app(WorkspaceMembers::class)->members($this->workspace))->pluck('user_id')->all();

        return (int) array_search($member->getKey(), $ids, true);
    }
}

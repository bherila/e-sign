<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Agent permissions per person and per credential (issue #249,
 * docs/operations/workspace-settings.md "Agent permissions"), replacing the workspace-wide
 * "Agents may send envelopes" switch (`workspaces.agents_may_send`).
 *
 * Each membership gets two permissions, each stored twice: the ceiling an owner or administrator
 * sets, and the person's own choice, which can only narrow it. What applies is both together.
 *
 * - `agent_connect_ceiling` / `agent_connect_choice`: whether the person may connect agents to
 *   this workspace with OAuth. The ceiling defaults on, as everyone could before.
 * - `agent_send_ceiling` / `agent_send_choice`: whether those agents may send, cancel and resend
 *   invitations for them, over MCP and REST. The ceiling defaults off.
 *
 * Both choices default on: a person's own choice never widens anything, so "on" only means "I do
 * not narrow what I was allowed".
 *
 * A service credential is the workspace's own integration, not a person. `mcp_may_send` is
 * whether its MCP send tools are offered; its REST access stays exactly what its scopes allow.
 *
 * Behaviour is preserved: where a workspace had agents_may_send on, every member's send ceiling
 * and every existing credential's flag start on.
 *
 * `workspaces.agents_may_send` itself is left in place and no longer read or written: the
 * release this one replaces still reads it, so a later release drops it (the deploy rule that a
 * migration is safe under the release it replaces, .github/workflows/README.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_memberships', function (Blueprint $table): void {
            $table->boolean('agent_connect_ceiling')->default(true);
            $table->boolean('agent_connect_choice')->default(true);
            $table->boolean('agent_send_ceiling')->default(false);
            $table->boolean('agent_send_choice')->default(true);
        });

        Schema::table('service_credentials', function (Blueprint $table): void {
            $table->boolean('mcp_may_send')->default(false);
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('service_credentials', function (Blueprint $table): void {
            $table->dropColumn('mcp_may_send');
        });

        Schema::table('workspace_memberships', function (Blueprint $table): void {
            $table->dropColumn(['agent_connect_ceiling', 'agent_connect_choice', 'agent_send_ceiling', 'agent_send_choice']);
        });
    }

    /** Where agents could send before, they still can: the members' ceiling and the credentials' flag. */
    private function backfill(): void
    {
        if (! Schema::hasColumn('workspaces', 'agents_may_send')) {
            return;
        }

        $sending = DB::table('workspaces')->where('agents_may_send', true)->pluck('id')->all();

        foreach (array_chunk($sending, 500) as $chunk) {
            DB::table('workspace_memberships')->whereIn('workspace_id', $chunk)->update(['agent_send_ceiling' => true]);
            DB::table('service_credentials')->whereIn('workspace_id', $chunk)->update(['mcp_may_send' => true]);
        }
    }
};

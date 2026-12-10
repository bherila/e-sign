<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drops `workspaces.agents_may_send`, the workspace-wide "Agents may send envelopes" switch that
 * per-person agent permissions replaced (docs/operations/workspace-settings.md, "Agent
 * permissions").
 *
 * 2026_12_16_000001 copied what the column allowed into the memberships' send ceilings and the
 * credentials' `mcp_may_send`, and stopped reading or writing it. It was kept for one release
 * because the release before that one still read it; every release since reads nothing from it,
 * so dropping it is safe under the release this one replaces (.github/workflows/README.md).
 *
 * `down()` restores the column empty (off everywhere). What it allowed lives on in the
 * per-person permissions, which a rollback leaves alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('workspaces', 'agents_may_send')) {
            return;
        }

        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropColumn('agents_may_send');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('workspaces', 'agents_may_send')) {
            return;
        }

        Schema::table('workspaces', function (Blueprint $table): void {
            $table->boolean('agents_may_send')->default(false)->after('show_save_for_later');
        });
    }
};

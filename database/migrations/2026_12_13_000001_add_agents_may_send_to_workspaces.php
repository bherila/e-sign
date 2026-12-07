<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Agents may send envelopes" (docs/api/mcp-v1.md, "Sending"): whether an agent connected to
 * the workspace through the MCP endpoint may send, cancel, and resend invitations, or only
 * prepare drafts that a person sends.
 *
 * Not null and false by default, so every existing workspace starts with it off and nothing an
 * agent could do changes with this release. Only an owner or administrator turns it on, on the
 * workspace's Settings page, and every change is audited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->boolean('agents_may_send')->default(false)->after('show_save_for_later');
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropColumn('agents_may_send');
        });
    }
};

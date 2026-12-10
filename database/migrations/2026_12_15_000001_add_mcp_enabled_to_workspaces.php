<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "MCP access" (docs/api/mcp-v1.md, "Switching it off"): the workspace's own switch for its MCP
 * endpoint. Off, `/api/v1/mcp` answers 404 to every caller whose credential or OAuth connection
 * belongs to this workspace; the REST API is untouched.
 *
 * Not null and true by default, so nothing changes for a workspace with this release: nothing
 * reaches the endpoint without a service credential holding `mcp:use` or a person's consented
 * OAuth connection in any case. Only an owner or administrator changes it, on the workspace's
 * Settings page, and every change is audited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->boolean('mcp_enabled')->default(true)->after('agents_may_send');
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropColumn('mcp_enabled');
        });
    }
};

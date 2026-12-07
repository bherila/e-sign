<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * One row per OAuth connection an agent holds in a workspace: a person, a client, and the
 * workspace the person chose on the consent screen (issue #243, the "Connected agents" page).
 *
 * Passport's token rows are short-lived scratch, rotated on every refresh and purged daily, so
 * they cannot say when a connection was made or when it was last used. This row can: it is
 * written when a token is first issued for the three, its scopes and audience follow the latest
 * token, and `last_used_at` is touched (at most once a minute) when an agent authenticates with
 * it. Whether a connection is live is still decided by its tokens, never by this row
 * (App\Domain\Identity\OAuth\AgentConnections), so a row left behind authorizes nothing.
 *
 * Connections made before this release are backfilled from the access tokens that carry a
 * workspace, with the earliest one's time as when it was made.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_connections', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Passport's client key (a UUID), as its own token rows store it.
            $table->string('client_id', 191);
            $table->string('resource', 32)->nullable();
            $table->json('scopes')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('last_used_at')->nullable();

            $table->unique(['workspace_id', 'user_id', 'client_id']);
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_connections');
    }

    private function backfill(): void
    {
        if (! Schema::hasTable('oauth_access_tokens') || ! Schema::hasColumn('oauth_access_tokens', 'workspace_id')) {
            return;
        }

        // Joined, so a token whose workspace or person no longer exists is left out.
        $rows = DB::table('oauth_access_tokens as token')
            ->join('workspaces', 'workspaces.id', '=', 'token.workspace_id')
            ->join('users', 'users.id', '=', 'token.user_id')
            ->orderBy('token.created_at')
            ->get(['token.workspace_id', 'token.user_id', 'token.client_id', 'token.scopes', 'token.created_at']);

        $connections = [];

        foreach ($rows as $row) {
            $key = $row->workspace_id.'|'.$row->user_id.'|'.$row->client_id;
            $decoded = is_string($row->scopes) ? json_decode($row->scopes, true) : null;
            $connections[$key] = [
                'public_id' => $connections[$key]['public_id'] ?? (string) Str::ulid(),
                'workspace_id' => $row->workspace_id,
                'user_id' => $row->user_id,
                'client_id' => (string) $row->client_id,
                'resource' => null,
                // The latest token's scopes, as a refresh carries them forward.
                'scopes' => json_encode(is_array($decoded) ? array_values($decoded) : []),
                'created_at' => $connections[$key]['created_at'] ?? ($row->created_at ?? now()),
                'last_used_at' => null,
            ];
        }

        foreach (array_chunk(array_values($connections), 200) as $chunk) {
            DB::table('agent_connections')->insertOrIgnore($chunk);
        }
    }
};

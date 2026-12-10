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
 * Tokens are issued under the row's lock, and a disconnect marks it `disconnected_at` and keeps
 * it, so a token request already in flight cannot bring the connection back.
 *
 * Connections made before this release are backfilled from the tokens that carry a workspace:
 * the access tokens, and the refresh tokens still able to renew, whose access token may already
 * have expired or been purged. The earliest token's time is when it was made.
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
            $table->dateTime('disconnected_at')->nullable();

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
        $connections = [];

        foreach ([...$this->accessTokenGrants(), ...$this->refreshTokenGrants()] as $row) {
            if ($row->user_id === null || $row->client_id === null || $row->client_id === '') {
                continue;
            }

            $key = $row->workspace_id.'|'.$row->user_id.'|'.$row->client_id;
            $decoded = is_string($row->scopes) ? json_decode($row->scopes, true) : null;
            $seen = $connections[$key] ?? null;

            $connections[$key] = [
                'public_id' => $seen['public_id'] ?? (string) Str::ulid(),
                'workspace_id' => $row->workspace_id,
                'user_id' => $row->user_id,
                'client_id' => (string) $row->client_id,
                'resource' => null,
                // The latest access token's scopes, as a refresh carries them forward.
                'scopes' => is_array($decoded) ? json_encode(array_values($decoded)) : ($seen['scopes'] ?? json_encode([])),
                // Access tokens come first, oldest first, so the first one seen is the earliest.
                'created_at' => $seen['created_at'] ?? ($row->created_at ?? now()),
                'last_used_at' => null,
                'disconnected_at' => null,
            ];
        }

        foreach (array_chunk(array_values($connections), 200) as $chunk) {
            DB::table('agent_connections')->insertOrIgnore($chunk);
        }
    }

    /**
     * Every access token that carries a workspace, oldest first. Joined, so a token whose
     * workspace or person no longer exists is left out.
     *
     * @return list<object>
     */
    private function accessTokenGrants(): array
    {
        if (! Schema::hasTable('oauth_access_tokens') || ! Schema::hasColumn('oauth_access_tokens', 'workspace_id')) {
            return [];
        }

        return DB::table('oauth_access_tokens as token')
            ->join('workspaces', 'workspaces.id', '=', 'token.workspace_id')
            ->join('users', 'users.id', '=', 'token.user_id')
            ->orderBy('token.created_at')
            ->get(['token.workspace_id', 'token.user_id', 'token.client_id', 'token.scopes', 'token.created_at'])
            ->all();
    }

    /**
     * The refresh tokens that carry a workspace and can still renew. The person and client come
     * from its access token when that row survives, else from the refresh token's own columns.
     *
     * @return list<object>
     */
    private function refreshTokenGrants(): array
    {
        if (! Schema::hasTable('oauth_refresh_tokens') || ! Schema::hasColumn('oauth_refresh_tokens', 'workspace_id')) {
            return [];
        }

        $hasUser = Schema::hasColumn('oauth_refresh_tokens', 'provider_user_id');
        $hasClient = Schema::hasColumn('oauth_refresh_tokens', 'client_id');

        $rows = DB::table('oauth_refresh_tokens as refresh')
            ->join('workspaces', 'workspaces.id', '=', 'refresh.workspace_id')
            ->leftJoin('oauth_access_tokens as access', 'access.id', '=', 'refresh.access_token_id')
            ->where('refresh.revoked', false)
            ->where('refresh.expires_at', '>', now())
            ->get(array_values(array_filter([
                'refresh.workspace_id',
                'access.user_id as access_user_id',
                'access.client_id as access_client_id',
                'access.created_at as access_created_at',
                $hasUser ? 'refresh.provider_user_id as refresh_user_id' : null,
                $hasClient ? 'refresh.client_id as refresh_client_id' : null,
            ])));

        $users = DB::table('users')
            ->whereIn('id', $rows->map(static fn (object $row): mixed => $row->access_user_id ?? $row->refresh_user_id ?? null)->filter()->unique()->values()->all())
            ->pluck('id')
            ->flip();

        return $rows
            ->map(static function (object $row): object {
                $user = $row->access_user_id ?? $row->refresh_user_id ?? null;

                return (object) [
                    'workspace_id' => $row->workspace_id,
                    'user_id' => $user === null || $user === '' ? null : (int) $user,
                    'client_id' => $row->refresh_client_id ?? $row->access_client_id ?? null,
                    'scopes' => null,
                    'created_at' => $row->access_created_at,
                ];
            })
            ->filter(static fn (object $row): bool => $row->user_id !== null && $users->has($row->user_id))
            ->values()
            ->all();
    }
};

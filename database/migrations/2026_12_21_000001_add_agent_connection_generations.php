<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Durable revocation of agent connections (issue #279, docs/operations/agent-oauth.md
 * "Generations").
 *
 * `agent_connections.generation` counts how many times a connection (one person, one client,
 * one workspace) has been ended: a disconnect, the person's removal from the workspace, or their
 * agent permissions there turning connect off each add one, and nothing ever lowers it. Every
 * authorization code, access token and refresh token records, in `agent_connection_generation`,
 * the generation it was issued under, copied from the consent it descends from. A credential is
 * issued, renewed and accepted only while its generation is still the connection's, so one that
 * survived an end in any way (a request in flight, a missed row) stays dead after the person
 * reconnects, rejoins or is allowed to connect again.
 *
 * Expand-only, and safe while the previous release still runs: the counter defaults to 0 and
 * the stamps are nullable, which that release neither reads nor writes.
 *
 * Credentials issued before this release are stamped with generation 0 here, once, when they can
 * still be attributed to a live connection: unrevoked and unexpired, of a connection record that
 * exists and is not disconnected, and (where the credential's age is known) not older than the
 * connection's latest consent. Everything else stays unstamped, which the application refuses:
 * a credential that a disconnect or removal should already have ended is never adopted. The
 * stamps are written only where none is set and no generation is ever changed, so the backfill
 * cannot resurrect anything; it runs only here, never again after this release enforces stamps.
 */
return new class extends Migration
{
    private const string COLUMN = 'agent_connection_generation';

    private const array CREDENTIAL_TABLES = ['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens'];

    public function up(): void
    {
        Schema::table('agent_connections', function (Blueprint $table): void {
            $table->unsignedBigInteger('generation')->default(0);
        });

        foreach (self::CREDENTIAL_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->unsignedBigInteger(self::COLUMN)->nullable();
            });
        }

        $this->backfill();
    }

    public function down(): void
    {
        foreach (self::CREDENTIAL_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropColumn(self::COLUMN);
            });
        }

        Schema::table('agent_connections', function (Blueprint $table): void {
            $table->dropColumn('generation');
        });
    }

    private function backfill(): void
    {
        $now = now();

        foreach (DB::table('agent_connections')->whereNull('disconnected_at')->lazyById(200) as $connection) {
            $stamp = [self::COLUMN => (int) $connection->generation];
            $since = $connection->created_at;

            // Access tokens: of this connection, made at or after its latest consent.
            $ofConnection = DB::table('oauth_access_tokens')
                ->where('workspace_id', $connection->workspace_id)
                ->where('user_id', $connection->user_id)
                ->where('client_id', $connection->client_id)
                ->where('revoked', false)
                ->where('created_at', '>=', $since);

            // Parents of refresh tokens are taken whatever their expiry: an idle agent's access
            // token lapses within minutes while its refresh token stays live for weeks.
            $accessIds = (clone $ofConnection)->pluck('id')->all();

            (clone $ofConnection)
                ->where('expires_at', '>', $now)
                ->whereNull(self::COLUMN)
                ->update($stamp);

            // Refresh tokens: through their access token when its row survives (and is this
            // connection's, unrevoked and from after its latest consent, expired or not), else by
            // their own owner and client.
            DB::table('oauth_refresh_tokens')
                ->where('workspace_id', $connection->workspace_id)
                ->where('revoked', false)
                ->where('expires_at', '>', $now)
                ->whereNull(self::COLUMN)
                ->where(static function (Builder $query) use ($accessIds, $connection): void {
                    $query->whereIn('access_token_id', $accessIds === [] ? [''] : $accessIds)
                        ->orWhere(static function (Builder $orphan) use ($connection): void {
                            $orphan->where('provider_user_id', (string) $connection->user_id)
                                ->where('client_id', $connection->client_id)
                                ->whereNotExists(static fn (Builder $exists) => $exists
                                    ->from('oauth_access_tokens')
                                    ->whereColumn('oauth_access_tokens.id', 'oauth_refresh_tokens.access_token_id'));
                        });
                })
                ->update($stamp);

            // Authorization codes live minutes; one still unrevoked for a live connection is a
            // consent given since it was made, or is refused at exchange either way.
            DB::table('oauth_auth_codes')
                ->where('workspace_id', $connection->workspace_id)
                ->where('user_id', $connection->user_id)
                ->where('client_id', $connection->client_id)
                ->where('revoked', false)
                ->where('expires_at', '>', $now)
                ->whereNull(self::COLUMN)
                ->update($stamp);
        }
    }
};

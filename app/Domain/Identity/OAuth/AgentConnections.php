<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Models\User;
use BWH\Auth\OAuth\Server\OAuthResourceIndicator;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Exception\OAuthServerException;
use RuntimeException;

/**
 * The OAuth connections agents hold in a workspace, for the Connected agents page (issue #243,
 * docs/operations/workspace-settings.md "Connected agents"): what is connected, and the
 * disconnect.
 *
 * A connection is one person, one client, one workspace. It is **live** while Passport holds an
 * unrevoked, unexpired access or refresh token for the three and the client itself is not
 * revoked: exactly what decides whether the agent can still call. **What it can do** is read
 * from those same tokens, grant by grant ({@see self::live()}): one client can hold a REST grant
 * and a narrower MCP grant at once, each usable until it is revoked or expires, so the page lists
 * the scopes of every live token for each protected resource, never just the latest one's. The
 * {@see AgentConnection} row only adds what tokens cannot say (when it was made, when it was last
 * used, and the latest token's scopes and audience, which are activity bookkeeping), and is never
 * read to say what a connection may do; the one thing it decides is whether a credential's
 * generation is still current.
 *
 * It is also what makes an end stick: its `generation` ({@see AgentConnection}). A disconnect,
 * the person's removal from the workspace and their agent permissions turning connect off each
 * advance it under the row's lock, in the same transaction that revokes the connection's
 * credentials ({@see self::disconnect()}, {@see self::removeMember()},
 * {@see self::disconnectPerson()}). Every credential records the generation it descends from,
 * captured when the person approved the consent ({@see self::captureConsent()}) and copied from
 * code to token to refresh token, and each is issued under the same lock only while that is
 * still the row's ({@see self::issueAuthCode()}, {@see self::issueAccessToken()},
 * {@see self::issueRefreshToken()}); App\Http\Middleware\AuthenticateApiCaller compares it on
 * every call. So a request that was already in flight when the connection ended issues nothing
 * afterwards, even once the person has consented again, rejoined, or been allowed to connect
 * again: those start from the new generation, never from the old one. `disconnected_at` is
 * what the page shows, cleared by a fresh consent; it is no longer what refuses.
 *
 * Lock order, everywhere: the person's membership row, then connection rows (by id), then
 * Passport's rows. The auth package's refresh-family lock, when a token is persisted, is taken
 * before any of these, and never from inside a path that holds them.
 *
 * This is deliberately workspace-scoped rather than auth-laravel's own connected-clients view
 * (`ApiCredentialService::connectedClients()`/`disconnectClient()`), which is per person across
 * everything they have connected: on this page an administrator sees and ends the connections
 * into *their* workspace, and disconnecting one never touches the same client's connection to
 * the person's other workspaces.
 */
final readonly class AgentConnections
{
    public const DISCONNECTED_ACTION = 'identity.agent_connection_disconnected';

    /** `last_used_at` is written at most this often per connection, as for service credentials. */
    public const LAST_USED_THROTTLE_SECONDS = 60;

    public function __construct(
        private AgentTokens $tokens,
        private AuditRecorder $audit,
    ) {}

    /**
     * The approval of a consent: the person may connect agents to this workspace now, and the
     * connection's current generation is the one every credential of this grant will carry.
     * Makes the connection's row if this is its first consent; only a consent ever does.
     *
     * @throws OAuthServerException When the person may not connect agents to this workspace.
     */
    public function captureConsent(Workspace $workspace, User $person, string $clientId): int
    {
        self::assertOneConnection();

        return DB::transaction(function () use ($workspace, $person, $clientId): int {
            $this->assertMayConnect((int) $workspace->getKey(), $person->getKey());

            return $this->locked((int) $workspace->getKey(), $person->getKey(), $clientId, create: true)->generation;
        });
    }

    /**
     * Store an authorization code ({@see WorkspaceBoundAuthCodeRepository}): `$persist` runs under
     * the connection's lock, and only while the generation the consent captured is still current.
     *
     * @throws OAuthServerException When the connection was ended since the consent was approved.
     */
    public function issueAuthCode(int $workspaceId, int|string $userId, string $clientId, int $generation, Closure $persist): void
    {
        self::assertOneConnection();

        DB::transaction(function () use ($workspaceId, $userId, $clientId, $generation, $persist): void {
            $this->assertMayConnect($workspaceId, $userId);
            self::assertCurrent($this->locked($workspaceId, $userId, $clientId), $generation);

            $persist();
        });
    }

    /**
     * Store an access token for a person, a client and a workspace
     * ({@see WorkspaceBoundAccessTokenRepository}): `$persist` runs under this connection's lock,
     * and only while `$generation`, the one the code or refresh token it was minted from
     * carries, is still the connection's. Records the latest token's scopes and audience, as
     * bookkeeping: what the connection may do is read from all its live tokens
     * ({@see self::live()}). On a connection marked disconnected only a fresh consent issues, and
     * it starts the connection afresh on the page.
     *
     * @param  list<string>  $scopes
     *
     * @throws OAuthServerException When the connection was ended since that grant, or is missing.
     */
    public function issueAccessToken(int $workspaceId, int|string $userId, string $clientId, int $generation, ?string $resource, array $scopes, Closure $persist): void
    {
        self::assertOneConnection();

        DB::transaction(function () use ($workspaceId, $userId, $clientId, $generation, $resource, $scopes, $persist): void {
            $this->assertMayConnect($workspaceId, $userId);
            $connection = $this->locked($workspaceId, $userId, $clientId);
            self::assertCurrent($connection, $generation);
            // Written through the query builder, which skips the model's casts.
            $latest = ['resource' => $resource, 'scopes' => json_encode(array_values($scopes), JSON_THROW_ON_ERROR)];

            if ($connection->disconnected_at !== null) {
                if (! $this->isFreshConsent()) {
                    throw self::disconnected();
                }

                $latest += ['disconnected_at' => null, 'created_at' => Date::now(), 'last_used_at' => null];
            }

            $persist();

            AgentConnection::query()->whereKey($connection->getKey())->update($latest);
        });
    }

    /**
     * Store the refresh token issued with an access token, under the same lock and the same
     * generation: refused when the connection was ended after that access token was stored, or
     * the access token itself was revoked meanwhile, so nothing is left to renew with.
     *
     * @throws OAuthServerException
     */
    public function issueRefreshToken(int $workspaceId, int|string $userId, string $clientId, int $generation, string $accessTokenId, Closure $persist): void
    {
        self::assertOneConnection();

        DB::transaction(function () use ($workspaceId, $userId, $clientId, $generation, $accessTokenId, $persist): void {
            $this->assertMayConnect($workspaceId, $userId);
            $connection = $this->locked($workspaceId, $userId, $clientId);
            self::assertCurrent($connection, $generation);

            if ($connection->disconnected_at !== null) {
                throw self::disconnected();
            }

            $parent = Passport::token()->newQuery()->whereKey($accessTokenId)->first(['revoked', 'agent_connection_generation']);

            if ($parent === null
                || (bool) $parent->getAttribute('revoked')
                || (string) $parent->getAttribute('agent_connection_generation') !== (string) $generation) {
                throw self::disconnected();
            }

            $persist();
        });
    }

    /**
     * The current generation of this person's connection of this client to this workspace, read
     * without a lock (authentication compares a token's with it on every call); null when there
     * is no connection, which no credential issued since generations exist can lack.
     */
    public static function currentGeneration(int $workspaceId, int|string $userId, string $clientId): ?int
    {
        $generation = AgentConnection::query()
            ->where('workspace_id', $workspaceId)
            ->where('user_id', (int) $userId)
            ->where('client_id', $clientId)
            ->value('generation');

        return is_numeric($generation) ? (int) $generation : null;
    }

    /**
     * End every connection this person's agents hold in this workspace, because their agent
     * permissions no longer let them connect agents here (App\Domain\Identity\Agents\
     * AgentPermissions). The same as a disconnect of each, in one go: every code, access token
     * and refresh token revoked, and each record kept, marked `disconnected_at`, and advanced a
     * generation, including records already disconnected (a consent pending on one of those
     * captured its generation), so nothing from before is ever issued or accepted again, even
     * once connect is turned back on.
     *
     * Runs inside the permission change's transaction, which already holds the person's
     * membership row: a token request in flight either stored its tokens before (revoked here)
     * or waits for that lock and then finds it may not connect, or that its generation is over
     * ({@see self::issueAccessToken()}). Audited by the caller, with the counts returned here.
     *
     * @return array{connections: int, access_tokens: int} Live connections marked, access tokens revoked.
     */
    public function disconnectPerson(Workspace $workspace, User $person): array
    {
        return DB::transaction(fn (): array => [
            'connections' => $this->end($workspace, $person, null),
            'access_tokens' => $this->tokens->revokeEveryClientFor($person, $workspace),
        ]);
    }

    /**
     * End every connection this person's agents hold in this workspace, because they were
     * removed from it (App\Domain\Identity\Services\WorkspaceMembers::remove(), which already
     * holds their membership row). Every code, access token and refresh token is revoked and each
     * record is kept as a barrier, marked and advanced a generation, so rejoining later does not
     * revive anything that was in flight: the person consents again. The page shows nothing of
     * it: it lists only connections that are not disconnected.
     *
     * Every use already re-checks membership, so this is what makes the end durable rather than
     * what makes it immediate.
     *
     * @return int Access tokens revoked.
     */
    public function removeMember(Workspace $workspace, User $person): int
    {
        return DB::transaction(function () use ($workspace, $person): int {
            $this->end($workspace, $person, null);

            return $this->tokens->revokeEveryClientFor($person, $workspace);
        });
    }

    /** An agent just authenticated with this grant: `last_used_at`, at most once a minute. */
    public function recordUse(AgentGrant $grant): void
    {
        $now = Date::now();

        AgentConnection::query()
            ->where('workspace_id', $grant->workspace->getKey())
            ->where('user_id', $grant->person->getKey())
            ->where('client_id', $grant->clientId)
            ->where(static fn ($query) => $query
                ->whereNull('last_used_at')
                ->orWhere('last_used_at', '<', $now->copy()->subSeconds(self::LAST_USED_THROTTLE_SECONDS)))
            ->update(['last_used_at' => $now]);
    }

    /**
     * The workspace's live connections, newest use first, each with its person, its client and
     * its live grants: for each protected resource its tokens reach (`mcp`, `rest`; null for a
     * token bound to no resource this installation still knows), the scopes its unrevoked,
     * unexpired access and refresh tokens carry together, before the role ceiling. `recorded` is
     * false when a live refresh token's access token row is gone, so its scopes are not in the
     * database: they are then the most its resource allows.
     *
     * @return list<array{connection: AgentConnection, client: Client, grants: list<array{resource: string|null, scopes: list<string>, recorded: bool}>}>
     */
    public function live(Workspace $workspace, ?User $onlyFor = null): array
    {
        $live = $this->liveGrants($workspace);

        if ($live === []) {
            return [];
        }

        $connections = AgentConnection::query()
            ->with('user')
            ->where('workspace_id', $workspace->getKey())
            ->whereNull('disconnected_at')
            ->when($onlyFor !== null, static fn ($query) => $query->where('user_id', $onlyFor?->getKey()))
            ->get()
            ->filter(static fn (AgentConnection $connection): bool => isset($live[self::key($connection->user_id, $connection->client_id)])
                && $connection->user instanceof User);

        $clients = Passport::client()->newQuery()
            ->whereKey($connections->pluck('client_id')->unique()->values()->all())
            ->where('revoked', false)
            ->get()
            ->keyBy(static fn (Client $client): string => (string) $client->getKey());

        $rows = [];

        foreach ($connections as $connection) {
            $client = $clients->get($connection->client_id);

            if ($client instanceof Client) {
                $rows[] = [
                    'connection' => $connection,
                    'client' => $client,
                    'grants' => self::grantList($live[self::key($connection->user_id, $connection->client_id)]),
                ];
            }
        }

        usort($rows, static fn (array $a, array $b): int => [
            $b['connection']->last_used_at?->getTimestamp() ?? 0,
            $b['connection']->created_at->getTimestamp(),
        ] <=> [
            $a['connection']->last_used_at?->getTimestamp() ?? 0,
            $a['connection']->created_at->getTimestamp(),
        ]);

        return $rows;
    }

    /** One live connection of this workspace by its public id, or null. */
    public function find(Workspace $workspace, string $publicId): ?AgentConnection
    {
        $connection = AgentConnection::query()
            ->with('user')
            ->where('workspace_id', $workspace->getKey())
            ->where('public_id', $publicId)
            ->whereNull('disconnected_at')
            ->first();

        if (! $connection instanceof AgentConnection) {
            return null;
        }

        return isset($this->liveGrants($workspace)[self::key($connection->user_id, $connection->client_id)]) ? $connection : null;
    }

    /**
     * End one connection: every authorization code, access token and refresh token this person's
     * client holds for this workspace is revoked, so the agent's next API call is refused and it
     * cannot renew. Download links it was already given are not credentials and stay valid until
     * they expire, at most 15 minutes after issue (docs/api/mcp-v1.md "Download links"). The row
     * stays, marked `disconnected_at` and advanced a generation, so a token request already in
     * flight issues nothing either, even after the person connects again. The client's
     * registration stays, so the person can connect it again, which takes their consent again.
     * Audited with who did it, whose it was, which client, and every
     * protected resource its live tokens reached (`resources`; `resource` is the latest token's).
     *
     * @return int Access tokens revoked.
     */
    public function disconnect(Workspace $workspace, AgentConnection $connection, User $actor): int
    {
        return DB::transaction(function () use ($workspace, $connection, $actor): int {
            // The issuing lock: a token request in flight either stored its tokens before this
            // (revoked below) or finds its generation over after it and issues nothing.
            $person = $connection->user ?? User::query()->whereKey($connection->user_id)->firstOrFail();
            $this->end($workspace, $person, $connection->client_id);

            $reached = array_map(
                static fn (int|string $resource): ?string => $resource === '' ? null : (string) $resource,
                array_keys($this->liveGrants($workspace)[self::key($connection->user_id, $connection->client_id)] ?? []),
            );
            $clientName = (string) Passport::client()->newQuery()->whereKey($connection->client_id)->value('name');
            $revoked = $this->tokens->revokeForClient($person, $workspace, $connection->client_id);

            $this->audit->record(AuditActor::user($actor), self::DISCONNECTED_ACTION, $workspace, [
                'workspace' => $workspace->public_id,
                'connection' => $connection->public_id,
                'user_id' => $connection->user_id,
                'own' => (int) $actor->getKey() === $connection->user_id,
                'oauth_client' => ['id' => $connection->client_id, 'name' => $clientName],
                'resource' => $connection->resource,
                'resources' => $reached,
                'access_tokens_revoked' => $revoked,
            ]);

            return $revoked;
        });
    }

    /**
     * Every grant in this workspace that can still call or renew, by `user_id|client_id`, then
     * by protected resource name ('' for none): the scopes its live tokens carry, and whether
     * they were all recorded.
     *
     * Access tokens carry their own scopes and resource. A refresh token carries its resource,
     * and can renew with at most the scopes of the access token it was issued with, read from
     * that token's row: `passport:purge` keeps an access token whose refresh token is still live.
     * Should that row be gone anyway, the refresh token is counted as the most its resource
     * allows, which is all the authorization server would let it renew with, and flagged.
     *
     * @return array<string, array<string, array{scopes: array<string, true>, recorded: bool}>>
     */
    private function liveGrants(Workspace $workspace): array
    {
        $now = CarbonImmutable::now();
        $live = [];
        $accessResource = self::resourceColumn('resource_column');
        $refreshResource = self::resourceColumn('refresh_token_resource_column');

        $access = Passport::token()->newQuery()->toBase()
            ->where('workspace_id', $workspace->getKey())
            ->where('revoked', false)
            ->where('expires_at', '>', $now)
            ->whereNotNull('user_id')
            ->get(['user_id', 'client_id', 'scopes', $accessResource.' as resource']);

        foreach ($access as $row) {
            self::addGrant($live, $row->user_id, $row->client_id, $row->resource, $row->scopes ?? '[]');
        }

        $tokens = Passport::token();
        $refresh = Passport::refreshToken()->getConnection()
            ->table(Passport::refreshToken()->getTable().' as refresh')
            ->leftJoin($tokens->getTable().' as access', 'access.'.$tokens->getKeyName(), '=', 'refresh.access_token_id')
            ->where('refresh.workspace_id', $workspace->getKey())
            ->where('refresh.revoked', false)
            ->where('refresh.expires_at', '>', $now)
            ->get([
                'access.'.$tokens->getKeyName().' as access_id',
                'access.user_id as access_user_id',
                'access.client_id as access_client_id',
                'access.scopes as access_scopes',
                'access.'.$accessResource.' as access_resource',
                'refresh.provider_user_id as refresh_user_id',
                'refresh.client_id as refresh_client_id',
                'refresh.'.$refreshResource.' as refresh_resource',
            ]);

        foreach ($refresh as $row) {
            self::addGrant(
                $live,
                $row->access_user_id ?? $row->refresh_user_id,
                $row->refresh_client_id ?? $row->access_client_id,
                $row->refresh_resource ?? $row->access_resource,
                $row->access_id !== null ? ($row->access_scopes ?? '[]') : null,
            );
        }

        return $live;
    }

    /**
     * Count one live token towards its grant. `$scopes` is the token's JSON scope list, or null
     * when it is not recorded anywhere.
     *
     * @param  array<string, array<string, array{scopes: array<string, true>, recorded: bool}>>  $live
     */
    private static function addGrant(array &$live, mixed $userId, mixed $clientId, mixed $resourceUri, ?string $scopes): void
    {
        if ($userId === null || $userId === '' || $clientId === null || $clientId === '') {
            return;
        }

        $resource = OAuthResourceIndicator::nameFor($resourceUri) ?? '';
        $grant = $live[self::key($userId, $clientId)][$resource] ?? ['scopes' => [], 'recorded' => true];

        if ($scopes === null) {
            $grant['recorded'] = false;
            // No token bound to no resource can carry a scope.
            $values = $resource === '' ? [] : self::resourceCeiling($resource);
        } else {
            $decoded = json_decode($scopes, true);
            $values = is_array($decoded) ? $decoded : [];
        }

        foreach ($values as $value) {
            if (is_string($value) && $value !== '') {
                $grant['scopes'][$value] = true;
            }
        }

        $live[self::key($userId, $clientId)][$resource] = $grant;
    }

    /**
     * One connection's grants for the page, by resource name, the unbound last.
     *
     * @param  array<string, array{scopes: array<string, true>, recorded: bool}>  $grants
     * @return list<array{resource: string|null, scopes: list<string>, recorded: bool}>
     */
    private static function grantList(array $grants): array
    {
        uksort($grants, static fn (string $a, string $b): int => [$a === '', $a] <=> [$b === '', $b]);

        $list = [];

        foreach ($grants as $resource => $grant) {
            $list[] = [
                'resource' => $resource === '' ? null : $resource,
                'scopes' => array_keys($grant['scopes']),
                'recorded' => $grant['recorded'],
            ];
        }

        return $list;
    }

    /**
     * The most a token for this protected resource can carry (config/bherila-auth.php).
     *
     * @return list<string>
     */
    private static function resourceCeiling(string $resource): array
    {
        return OAuthResourceIndicator::resources()[$resource]['scopes'] ?? array_keys(Scope::oauthCatalog());
    }

    /** The token tables' resource column, as the auth package names it. */
    private static function resourceColumn(string $key): string
    {
        $column = config('bherila-auth.oauth_server.'.$key, 'resource_uri');

        return is_string($column) && $column !== '' ? $column : 'resource_uri';
    }

    /**
     * The connection's row, locked for this transaction. Only a consent creates a missing one;
     * a code exchange or a renewal for a connection with no row is refused, never repaired.
     *
     * @throws OAuthServerException
     */
    private function locked(int $workspaceId, int|string $userId, string $clientId, bool $create = false): AgentConnection
    {
        $keys = ['workspace_id' => $workspaceId, 'user_id' => (int) $userId, 'client_id' => $clientId];

        if ($create) {
            // Two consents for a brand-new connection at once: the unique index keeps one row.
            AgentConnection::query()->insertOrIgnore([
                ...$keys,
                'public_id' => (string) Str::ulid(),
                'scopes' => json_encode([], JSON_THROW_ON_ERROR),
                'created_at' => Date::now(),
            ]);
        }

        return AgentConnection::query()->where($keys)->lockForUpdate()->first() ?? throw self::disconnected();
    }

    /**
     * End connections of this person in this workspace (one client's, or every one): lock them
     * in id order, advance every generation, and mark those not already marked. Called with the
     * membership row already locked where there is one, so the order is membership, connection.
     *
     * @return int Connections newly marked disconnected.
     */
    private function end(Workspace $workspace, User $person, ?string $clientId): int
    {
        $ids = AgentConnection::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $person->getKey())
            ->when($clientId !== null, static fn ($query) => $query->where('client_id', $clientId))
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return 0;
        }

        AgentConnection::query()->whereKey($ids)->increment('generation');

        return AgentConnection::query()->whereKey($ids)->whereNull('disconnected_at')->update(['disconnected_at' => Date::now()]);
    }

    /**
     * Passport's rows and the connection rows must be on the one connection whose transaction
     * these locks and checks run in; otherwise a credential could commit outside it. Refused
     * rather than issued.
     */
    private static function assertOneConnection(): void
    {
        if (Passport::token()->getConnection()->getName() !== DB::connection()->getName()) {
            throw new RuntimeException('passport.connection must be the application\'s default database connection for agent OAuth.');
        }
    }

    /**
     * Refuse a credential whose grant is from an earlier generation of the connection than its
     * current one: the connection was ended since, whatever has happened after.
     *
     * @throws OAuthServerException
     */
    private static function assertCurrent(AgentConnection $connection, int $generation): void
    {
        if ($connection->generation !== $generation) {
            throw self::disconnected();
        }
    }

    /**
     * Refuse to issue for a person whose agent permissions do not let them connect agents to
     * this workspace now, or who is no longer a member of it. Their membership row is read
     * under a shared lock, the first lock an issue takes: a permission change holds it for
     * update until its revocations commit, so an issue either finished before (and its tokens
     * are revoked) or reads the change.
     *
     * @throws OAuthServerException
     */
    private function assertMayConnect(int $workspaceId, int|string $userId): void
    {
        $membership = WorkspaceMembership::query()
            ->where('workspace_id', $workspaceId)
            ->where('user_id', (int) $userId)
            ->sharedLock()
            ->first();

        if (! $membership instanceof WorkspaceMembership || ! $membership->agentPermissions()->mayConnect()) {
            throw OAuthServerException::invalidGrant('You may not connect agents to this workspace.');
        }
    }

    /**
     * This token request exchanges an authorization code that is still unrevoked under the lock.
     * A disconnect revokes every code the connection holds, so such a code was issued after it,
     * on a consent the person gave again.
     */
    private function isFreshConsent(): bool
    {
        $codeId = app(OAuthWorkspaceBinding::class)->authCodeId();

        return $codeId !== null
            && Passport::authCode()->newQuery()->whereKey($codeId)->where('revoked', false)->exists();
    }

    private static function disconnected(): OAuthServerException
    {
        return OAuthServerException::invalidGrant('This connection was disconnected. Connect the agent again.');
    }

    private static function key(mixed $userId, mixed $clientId): string
    {
        return (string) $userId.'|'.(string) $clientId;
    }
}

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
 * read to authorize anything or to say what a connection may do.
 *
 * It is also what makes a disconnect stick. A token request that validated its refresh token or
 * code just before a disconnect would otherwise store fresh tokens just after it, which the
 * disconnect, having revoked only what existed, would never see. So every token is issued under
 * this row's lock ({@see self::issueAccessToken()}, {@see self::issueRefreshToken()}), the
 * disconnect takes the same lock and marks the row `disconnected_at`, and a marked row issues
 * nothing more until the person consents again: an authorization code still unrevoked under the
 * lock can only have been issued after the disconnect, which revoked every earlier one.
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
     * Store an access token for a person, a client and a workspace
     * ({@see WorkspaceBoundAccessTokenRepository}): `$persist` runs under this connection's lock.
     * First issue makes the row; later ones record the latest token's scopes and audience, as
     * bookkeeping: what the connection may do is read from all its live tokens
     * ({@see self::live()}). On a disconnected connection only a fresh consent issues, and it
     * starts the connection afresh.
     *
     * @param  list<string>  $scopes
     *
     * @throws OAuthServerException When the connection was disconnected and this is not a fresh consent.
     */
    public function issueAccessToken(int $workspaceId, int|string $userId, string $clientId, ?string $resource, array $scopes, Closure $persist): void
    {
        DB::transaction(function () use ($workspaceId, $userId, $clientId, $resource, $scopes, $persist): void {
            $this->assertMayConnect($workspaceId, $userId);
            $connection = $this->locked($workspaceId, $userId, $clientId);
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
     * Store the refresh token issued with an access token, under the same lock: refused when a
     * disconnect landed after that access token was stored, so nothing is left to renew with.
     *
     * @throws OAuthServerException
     */
    public function issueRefreshToken(int $workspaceId, int|string $userId, string $clientId, Closure $persist): void
    {
        DB::transaction(function () use ($workspaceId, $userId, $clientId, $persist): void {
            if ($this->locked($workspaceId, $userId, $clientId)->disconnected_at !== null) {
                throw self::disconnected();
            }

            $persist();
        });
    }

    /**
     * End every connection this person's agents hold in this workspace, because their agent
     * permissions no longer let them connect agents here (App\Domain\Identity\Agents\
     * AgentPermissions). The same as a disconnect of each, in one go: every code, access token
     * and refresh token revoked, and each record kept and marked `disconnected_at`, so only a
     * fresh consent, which the consent screen now refuses, could bring one back.
     *
     * Runs inside the permission change's transaction, which already holds the person's
     * membership row: a token request in flight either stored its tokens before (revoked here)
     * or waits for that lock and then finds it may not connect ({@see self::issueAccessToken()}).
     * Audited by the caller, with the counts returned here.
     *
     * @return array{connections: int, access_tokens: int} Connections marked, access tokens revoked.
     */
    public function disconnectPerson(Workspace $workspace, User $person): array
    {
        return DB::transaction(function () use ($workspace, $person): array {
            $ids = AgentConnection::query()
                ->where('workspace_id', $workspace->getKey())
                ->where('user_id', $person->getKey())
                ->whereNull('disconnected_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            $marked = $ids === [] ? 0 : AgentConnection::query()->whereKey($ids)->update(['disconnected_at' => Date::now()]);

            return [
                'connections' => $marked,
                'access_tokens' => $this->tokens->revokeEveryClientFor($person, $workspace),
            ];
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
     * stays, marked `disconnected_at`, so a token request already in flight issues nothing
     * either. The client's registration stays, so the person can connect it again, which takes
     * their consent again. Audited with who did it, whose it was, which client, and every
     * protected resource its live tokens reached (`resources`; `resource` is the latest token's).
     *
     * @return int Access tokens revoked.
     */
    public function disconnect(Workspace $workspace, AgentConnection $connection, User $actor): int
    {
        return DB::transaction(function () use ($workspace, $connection, $actor): int {
            // The issuing lock: a token request in flight either stored its tokens before this
            // (revoked below) or finds the mark after it and issues nothing.
            AgentConnection::query()->whereKey($connection->getKey())->lockForUpdate()->first();
            AgentConnection::query()->whereKey($connection->getKey())->update(['disconnected_at' => Date::now()]);

            $reached = array_map(
                static fn (int|string $resource): ?string => $resource === '' ? null : (string) $resource,
                array_keys($this->liveGrants($workspace)[self::key($connection->user_id, $connection->client_id)] ?? []),
            );
            $person = $connection->user ?? User::query()->whereKey($connection->user_id)->firstOrFail();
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

    /** The connection's row, created if this is its first token, locked for this transaction. */
    private function locked(int $workspaceId, int|string $userId, string $clientId): AgentConnection
    {
        $keys = ['workspace_id' => $workspaceId, 'user_id' => (int) $userId, 'client_id' => $clientId];

        // Two token requests for a brand-new connection at once: the unique index keeps one row.
        AgentConnection::query()->insertOrIgnore([
            ...$keys,
            'public_id' => (string) Str::ulid(),
            'scopes' => json_encode([], JSON_THROW_ON_ERROR),
            'created_at' => Date::now(),
        ]);

        return AgentConnection::query()->where($keys)->lockForUpdate()->firstOrFail();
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

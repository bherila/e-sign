<?php

declare(strict_types=1);

namespace App\Http\Controllers\Agents;

use App\Domain\Identity\Agents\AgentPermissionRefused;
use App\Domain\Identity\Agents\AgentPermissions;
use App\Domain\Identity\Agents\McpAccessSetting;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Identity\Credentials\ServiceCredentialIssuer;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Domain\Identity\OAuth\AgentConnection;
use App\Domain\Identity\OAuth\AgentConnections;
use App\Domain\Identity\OAuth\AgentScopeCeiling;
use App\Http\Controllers\Controller;
use App\Http\Requests\Agents\DisconnectAgentRequest;
use App\Http\Requests\Agents\RevokeAgentCredentialRequest;
use App\Http\Requests\Agents\ShowConnectedAgentsRequest;
use App\Http\Requests\Agents\UpdateAgentCredentialSendRequest;
use App\Http\Requests\Agents\UpdateOwnAgentPermissionsRequest;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Laravel\Passport\Client;

/**
 * A workspace's Connected agents page (issue #243, docs/operations/workspace-settings.md
 * "Connected agents"): the OAuth connections people have made to it and the service credentials
 * that may reach its MCP endpoint, with the disconnect and the revoke.
 *
 * Who sees what:
 *
 * - every member sees their own OAuth connections and may disconnect them, and sees and sets
 *   their own agent permissions here ("My agent permissions", issue #249), up to the ceilings
 *   an owner or administrator set on the members page;
 * - owners and administrators (the `update` permission) see everyone's, may disconnect any of
 *   them, and see and may revoke the service credentials holding `mcp:use`, and decide whether
 *   each of those may send.
 *
 * Every rule is AgentConnections', AgentPermissions' and ServiceCredentialIssuer's; this resolves
 * the request, calls them, and answers with the page's state. Every action is audited there.
 */
class ConnectedAgentsController extends Controller
{
    /** Recorded as the reason on the credential's revocation audit event. */
    public const REVOKE_REASON = 'Revoked on the Connected agents page.';

    public function __construct(
        private readonly AgentConnections $connections,
        private readonly AgentPermissions $permissions,
        private readonly McpAccessSetting $mcpAccess,
    ) {}

    public function index(ShowConnectedAgentsRequest $request): View|JsonResponse
    {
        $payload = $this->payload($request->workspace(), $request->currentUser(), $request->managesAgents());

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return view('agents.index', [
            'title' => 'Connected agents',
            'workspace' => $request->workspace(),
            'payload' => $payload,
        ]);
    }

    public function disconnect(DisconnectAgentRequest $request): JsonResponse
    {
        $this->connections->disconnect($request->workspace(), $request->connection(), $request->currentUser());

        return response()->json($this->payload($request->workspace(), $request->currentUser(), $request->managesAgents()));
    }

    public function revokeCredential(RevokeAgentCredentialRequest $request, ServiceCredentialIssuer $issuer): JsonResponse
    {
        $issuer->revoke($request->credential(), AuditActor::user($request->currentUser()), self::REVOKE_REASON);

        return response()->json($this->payload($request->workspace(), $request->currentUser(), true));
    }

    public function updateCredentialSend(UpdateAgentCredentialSendRequest $request): JsonResponse
    {
        $this->permissions->setCredentialMaySend($request->credential(), $request->currentUser(), $request->maySend());

        return response()->json($this->payload($request->workspace(), $request->currentUser(), true));
    }

    public function updateOwnPermissions(UpdateOwnAgentPermissionsRequest $request): JsonResponse
    {
        try {
            $this->permissions->setOwnChoices($request->workspace(), $request->currentUser(), $request->mayConnect(), $request->maySend());
        } catch (AgentPermissionRefused $refusal) {
            return response()->json(['message' => $refusal->getMessage(), 'code' => $refusal->reason], $refusal->status());
        }

        return response()->json($this->payload($request->workspace(), $request->currentUser(), $request->managesAgents()));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Workspace $workspace, User $viewer, bool $manages): array
    {
        $key = ['workspace' => $workspace->public_id];
        $roles = $workspace->memberships()->pluck('role', 'user_id');
        $mine = WorkspaceMembership::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $viewer->getKey())
            ->firstOrFail()
            ->agentPermissions();

        return [
            'workspace' => ['publicId' => $workspace->public_id, 'name' => $workspace->name],
            'viewer' => ['managesAgents' => $manages],
            'mcp' => [
                // The instance switch, then the workspace's own: either off and the endpoint is a 404.
                'instanceEnabled' => (bool) config('esign.mcp.enabled', false),
                'workspaceEnabled' => $this->mcpAccess->allows($workspace),
                'endpoint' => url('/api/v1/mcp'),
            ],
            // "My agent permissions": the ceilings are read-only here (the members page sets them).
            'me' => [
                'permissions' => $mine->toArray(),
                'url' => route('connected-agents.permissions.update', $key),
            ],
            'connections' => array_map(
                fn (array $row): array => $this->connectionRow($row['connection'], $row['client'], $row['grants'], $viewer, $manages, $roles->get($row['connection']->user_id), $key),
                $this->connections->live($workspace, $manages ? null : $viewer),
            ),
            // Only for those who may revoke them: a credential's label and prefix are an
            // administrator's business.
            'credentials' => $manages ? $this->credentials($workspace, $key) : null,
            'urls' => [
                'self' => route('connected-agents.index', $key),
                'settings' => $manages ? route('workspace-settings.edit', $key) : null,
                'members' => $manages ? route('members.index', $key) : null,
            ],
        ];
    }

    /**
     * @param  list<array{resource: string|null, scopes: list<string>, recorded: bool}>  $grants
     * @param  array{workspace: string}  $key
     * @return array<string, mixed>
     */
    private function connectionRow(AgentConnection $connection, Client $client, array $grants, User $viewer, bool $manages, mixed $role, array $key): array
    {
        $role = $role instanceof WorkspaceRole ? $role : WorkspaceRole::tryFrom((string) $role);
        $own = $connection->user_id === (int) $viewer->getKey();

        return [
            'id' => $connection->public_id,
            'client' => ['id' => (string) $client->getKey(), 'name' => (string) $client->name],
            'person' => ['name' => (string) $connection->user?->name, 'isYou' => $own],
            'role' => $role?->label(),
            // What the connection may do now: for each protected resource its live tokens reach,
            // every scope they carry, cut down to the person's role. Not the latest token's alone:
            // an earlier, broader grant stays usable until it is revoked or expires.
            'grants' => array_map(static fn (array $grant): array => [
                'resource' => $grant['resource'],
                'scopes' => $role === null ? [] : array_map(
                    static fn (Scope $scope): string => $scope->value,
                    AgentScopeCeiling::effective($grant['scopes'], $role),
                ),
                'scopesRecorded' => $grant['recorded'],
            ], $grants),
            'createdAt' => $connection->created_at->toIso8601String(),
            'lastUsedAt' => $connection->last_used_at?->toIso8601String(),
            'disconnectUrl' => $own || $manages
                ? route('connected-agents.connections.destroy', [...$key, 'connection' => $connection->public_id])
                : null,
        ];
    }

    /**
     * The usable service credentials that may reach the MCP endpoint.
     *
     * @param  array{workspace: string}  $key
     * @return list<array<string, mixed>>
     */
    private function credentials(Workspace $workspace, array $key): array
    {
        return ServiceCredential::query()
            ->where('workspace_id', $workspace->getKey())
            ->usable()
            ->orderBy('label')
            ->orderBy('id')
            ->get()
            ->filter(static fn (ServiceCredential $credential): bool => $credential->hasScope(Scope::McpUse))
            ->map(static fn (ServiceCredential $credential): array => [
                'prefix' => $credential->prefix,
                'label' => $credential->label,
                'scopes' => array_map(static fn (Scope $scope): string => $scope->value, $credential->grantedScopes()),
                'createdAt' => $credential->created_at->toIso8601String(),
                'lastUsedAt' => $credential->last_used_at?->toIso8601String(),
                'expiresAt' => $credential->expires_at?->toIso8601String(),
                // Whether its MCP send tools are offered; its REST access is its scopes'.
                'maySend' => (bool) $credential->mcp_may_send,
                'sendUrl' => route('connected-agents.credentials.send.update', [...$key, 'credential' => $credential->prefix]),
                'revokeUrl' => route('connected-agents.credentials.destroy', [...$key, 'credential' => $credential->prefix]),
            ])
            ->values()
            ->all();
    }
}

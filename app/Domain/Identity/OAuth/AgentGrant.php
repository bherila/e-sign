<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;

/**
 * A verified OAuth access token, as the rest of the application sees it: the person it acts
 * for, the one workspace it is bound to, that person's role and agent permissions there right
 * now, the client holding it, and what it may do.
 *
 * Built only by App\Http\Middleware\AuthenticateApiCaller after Passport has verified the
 * token's signature, expiry, revocation and audience, the workspace has been read from the
 * token's own row, and the person's membership of that workspace has been re-read. Nothing a
 * client sends contributes to it.
 */
final readonly class AgentGrant
{
    /**
     * @param  list<Scope>  $scopes  The token's scopes that the role also allows ({@see AgentScopeCeiling}).
     * @param  bool  $maySend  Whether the person's agent permissions let their agents send, cancel and
     *                         resend invitations (App\Domain\Identity\Agents\MemberAgentPermissions).
     */
    public function __construct(
        public User $person,
        public Workspace $workspace,
        public WorkspaceRole $role,
        public string $clientId,
        public string $clientName,
        public string $tokenId,
        public string $resource,
        public array $scopes,
        public bool $maySend,
    ) {}

    public function hasScope(Scope $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /**
     * Who an `Idempotency-Key` from this caller belongs to: the person, the workspace and the
     * client together, so two clients one person connected, or one client connected to two
     * workspaces, never replay each other's responses (database/migrations/
     * 2026_12_14_000007_add_oauth_owner_to_api_idempotency_keys.php).
     */
    public function idempotencyOwner(): string
    {
        return hash('sha256', implode("\n", [
            'oauth',
            (string) $this->person->getKey(),
            (string) $this->workspace->getKey(),
            $this->clientId,
        ]));
    }

    /**
     * The client as the audit trail names it.
     *
     * @return array{id: string, name: string}
     */
    public function clientForAudit(): array
    {
        return ['id' => $this->clientId, 'name' => $this->clientName];
    }
}

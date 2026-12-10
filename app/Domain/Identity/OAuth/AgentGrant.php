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
     * @param  string|null  $connectionId  The public id of the {@see AgentConnection} for this person, client and
     *                                     workspace, for log lines. Every OAuth grant has one: a token is
     *                                     accepted only while its generation is that connection's.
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
        public ?string $connectionId = null,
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
     * How a log line names this grant: identifiers only, never the person's name or email
     * address and never the token.
     *
     * - `person_ref`: the person, as an opaque keyed reference ({@see LogPseudonym::person()}).
     * - `connection_id`: the connection (this person, this client, this workspace), the public id
     *   the Connected agents page and the `identity.agent_connection_disconnected` audit event use.
     *   It survives every refresh, disconnect and fresh consent, so it names the connection, not
     *   a refresh-token family: one connection can hold several families over time (one per
     *   consent), which the auth package records in `oauth_refresh_token_families`.
     * - `token_ref`: the one access token used ({@see LogPseudonym::token()}), which changes on
     *   every refresh, so a call made with a token issued before a disconnect can be told from one
     *   made after a fresh consent.
     *
     * @return array{oauth_client_id: string, person_ref: string, connection_id: string|null, token_ref: string}
     */
    public function logContext(): array
    {
        return [
            'oauth_client_id' => $this->clientId,
            'person_ref' => LogPseudonym::person((int) $this->person->getKey()),
            'connection_id' => $this->connectionId,
            'token_ref' => LogPseudonym::token($this->tokenId),
        ];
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

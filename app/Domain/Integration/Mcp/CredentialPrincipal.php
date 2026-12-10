<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Identity\Credentials\CurrentPrincipal;
use App\Domain\Identity\Credentials\Scope;
use Bherila\McpLaravelBridge\Capabilities\AuthenticatedPrincipal;

/**
 * The caller of the MCP endpoint, as the bridge's availability check sees it: the scopes its
 * credential holds, nothing else. The credential is a service credential, or an agent's OAuth
 * token (issue #242), whose scopes are already only those its person's role allows
 * (App\Domain\Identity\OAuth\AgentScopeCeiling).
 *
 * Tools are decided by scope alone, exactly as the REST route each one calls decides it: no
 * permissions and no groups. A scope string this application does not define is never held.
 *
 * It also carries the one permission that decides tools beyond scope: whether this connection
 * may send envelopes ({@see AgentSendPolicy}), read when the connection's request is made. For a
 * person's OAuth connection, that is their agent permissions in the workspace
 * (App\Domain\Identity\Agents\MemberAgentPermissions); for a service credential, its own
 * `mcp_may_send` flag, set on the Connected agents page.
 */
final readonly class CredentialPrincipal implements AuthenticatedPrincipal
{
    /**
     * @param  list<Scope>  $scopes
     */
    public function __construct(
        private array $scopes,
        private bool $maySend = false,
    ) {}

    /**
     * The request's principal: its scopes, and whether it may send, from the person's agent
     * permissions as the API caller middleware read them, or from the service credential's flag.
     */
    public static function of(CurrentPrincipal $principal): self
    {
        $grant = $principal->agentGrant();
        $maySend = $grant !== null
            ? $grant->maySend
            : (bool) $principal->credential()?->mcp_may_send;

        return new self($principal->grantedScopes(), $maySend);
    }

    /** Whether this connection may send, cancel and resend invitations, as it stood when this request began. */
    public function maySend(): bool
    {
        return $this->maySend;
    }

    public function hasScope(string $scope): bool
    {
        $known = Scope::tryFrom($scope);

        return $known !== null && in_array($known, $this->scopes, true);
    }

    public function can(string $permission): bool
    {
        return false;
    }

    public function allowsGroup(?string $group): bool
    {
        return $group === null;
    }

    public function isAuthenticated(): bool
    {
        return true;
    }
}

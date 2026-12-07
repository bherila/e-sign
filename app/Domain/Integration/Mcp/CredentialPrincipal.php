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
 * It also carries the one workspace setting that decides tools beyond scope: whether agents may
 * send envelopes ({@see AgentSendPolicy}), read when the connection's request is made.
 */
final readonly class CredentialPrincipal implements AuthenticatedPrincipal
{
    /**
     * @param  list<Scope>  $scopes
     */
    public function __construct(
        private array $scopes,
        private bool $agentsMaySend = false,
    ) {}

    /** The request's principal, with the workspace setting read for it. */
    public static function of(CurrentPrincipal $principal, bool $agentsMaySend): self
    {
        return new self($principal->grantedScopes(), $agentsMaySend);
    }

    /** The workspace's "Agents may send envelopes" setting, as it stood when this request began. */
    public function agentsMaySend(): bool
    {
        return $this->agentsMaySend;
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

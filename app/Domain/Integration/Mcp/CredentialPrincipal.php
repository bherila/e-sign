<?php

declare(strict_types=1);

namespace App\Domain\Integration\Mcp;

use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Credentials\ServiceCredential;
use Bherila\McpLaravelBridge\Capabilities\AuthenticatedPrincipal;

/**
 * The caller of the MCP endpoint, as the bridge's availability check sees it: a service
 * credential and the scopes it was granted, nothing else.
 *
 * A service credential has no person behind it, so it has no permissions and no groups; every
 * tool is decided by scope alone, exactly as the REST route it calls decides it. A scope string
 * this application does not define is never held.
 *
 * It also carries the one workspace setting that decides tools beyond scope: whether agents may
 * send envelopes ({@see AgentSendPolicy}), read when the connection's request is made.
 */
final readonly class CredentialPrincipal implements AuthenticatedPrincipal
{
    public function __construct(
        private ServiceCredential $credential,
        private bool $agentsMaySend = false,
    ) {}

    /** The workspace's "Agents may send envelopes" setting, as it stood when this request began. */
    public function agentsMaySend(): bool
    {
        return $this->agentsMaySend;
    }

    public function hasScope(string $scope): bool
    {
        $known = Scope::tryFrom($scope);

        return $known !== null && $this->credential->hasScope($known);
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

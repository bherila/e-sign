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
 */
final readonly class CredentialPrincipal implements AuthenticatedPrincipal
{
    public function __construct(private ServiceCredential $credential) {}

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

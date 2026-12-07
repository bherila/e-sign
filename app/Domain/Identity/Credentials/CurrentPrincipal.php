<?php

declare(strict_types=1);

namespace App\Domain\Identity\Credentials;

use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\OAuth\AgentGrant;
use App\Models\User;
use RuntimeException;

/**
 * The principal acting in the current request: a service credential, or an agent holding a
 * person's OAuth token for one workspace (an {@see AgentGrant}, issue #242). At most one of the
 * two is bound, and either way there is exactly one workspace.
 *
 * Registered as a scoped binding in AppServiceProvider, so there is one instance per request
 * and per queue job and never a value left over from the previous caller.
 * App\Http\Middleware\AuthenticateServiceCredential binds a credential and
 * App\Http\Middleware\AuthenticateApiCaller an agent grant; nothing else binds it.
 *
 * Downstream code asks this object for the workspace *before* it looks a resource up:
 *
 *     $envelope = Envelope::query()
 *         ->where('workspace_id', $principal->workspaceIdOrFail())
 *         ->where('public_id', $request->route('id'))
 *         ->firstOrFail();
 *
 * and not the other way round. Loading a record by its identifier and then comparing its
 * workspace is the bug docs/HANDOFF.md section 10 rules out ("identifiers and foreign keys
 * must not bypass scope"): it leaks existence through timing and error shape even when it
 * ends in a 403, and one forgotten comparison is a cross-tenant read.
 *
 * The credential is also on `$request->attributes`, which is the right place for middleware
 * and controllers that already have a Request. This service is for everything that does not
 * — domain services, jobs, policies — so that "which workspace am I in" never has to be
 * threaded through a constructor argument that someone can forget to pass.
 */
final class CurrentPrincipal
{
    private ?ServiceCredential $credential = null;

    private ?AgentGrant $grant = null;

    /**
     * Called once, by the authentication middleware, after the secret has been verified.
     */
    public function bind(ServiceCredential $credential): void
    {
        $this->credential = $credential;
        $this->grant = null;
    }

    /**
     * Called once, by the authentication middleware, after the token, its workspace and the
     * person's membership have been verified.
     */
    public function bindAgentGrant(AgentGrant $grant): void
    {
        $this->grant = $grant;
        $this->credential = null;
    }

    public function isAuthenticated(): bool
    {
        return $this->credential !== null || $this->grant !== null;
    }

    public function isServiceCredential(): bool
    {
        return $this->credential !== null;
    }

    public function isAgentGrant(): bool
    {
        return $this->grant !== null;
    }

    public function agentGrant(): ?AgentGrant
    {
        return $this->grant;
    }

    /** The person an agent acts for; null for a service credential. */
    public function person(): ?User
    {
        return $this->grant?->person;
    }

    public function credential(): ?ServiceCredential
    {
        return $this->credential;
    }

    public function credentialOrFail(): ServiceCredential
    {
        return $this->credential ?? throw new RuntimeException(
            'No service credential is bound to this request. '.
            'Routes that read the current principal must run behind the service-credential middleware.'
        );
    }

    public function workspace(): ?Workspace
    {
        return $this->grant?->workspace ?? $this->credential?->workspace;
    }

    public function workspaceOrFail(): Workspace
    {
        if ($this->grant !== null) {
            return $this->grant->workspace;
        }

        $workspace = $this->credentialOrFail()->workspace;

        if (! $workspace instanceof Workspace) {
            throw new RuntimeException('The bound service credential has no workspace.');
        }

        return $workspace;
    }

    public function workspaceId(): ?int
    {
        if ($this->grant !== null) {
            return (int) $this->grant->workspace->getKey();
        }

        return $this->credential?->workspace_id;
    }

    public function workspaceIdOrFail(): int
    {
        if ($this->grant !== null) {
            return (int) $this->grant->workspace->getKey();
        }

        return $this->credentialOrFail()->workspace_id;
    }

    /**
     * For an agent grant, the token's scopes that the person's role also allows.
     *
     * @return list<Scope>
     */
    public function grantedScopes(): array
    {
        if ($this->grant !== null) {
            return $this->grant->scopes;
        }

        return $this->credential?->grantedScopes() ?? [];
    }

    public function hasScope(Scope $scope): bool
    {
        if ($this->grant !== null) {
            return $this->grant->hasScope($scope);
        }

        return $this->credential !== null && $this->credential->hasScope($scope);
    }

    /**
     * Fail closed unless the current principal holds `$scope`.
     *
     * @throws MissingScope
     */
    public function requireScope(Scope $scope): void
    {
        $scope->requiresScope($this->grantedScopes());
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Agents;

use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * DELETE /workspaces/{workspace}/agents/credentials/{credential}: revoke a service credential that
 * holds `mcp:use`, from the Connected agents page. Owners and administrators.
 *
 * The credential is looked up inside this workspace, by its public prefix, and only among the
 * usable credentials holding `mcp:use` the page lists, so another workspace's credential, or one
 * that is not an agent's, is a 404 here. Revoking it is the operator command's revocation
 * (App\Domain\Identity\Credentials\ServiceCredentialIssuer::revoke()): the whole credential, on
 * every surface, since a credential's scopes are fixed when it is issued.
 */
class RevokeAgentCredentialRequest extends WorkspaceScopedRequest
{
    private ?ServiceCredential $resolvedCredential = null;

    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::Update;
    }

    public function credential(): ServiceCredential
    {
        if ($this->resolvedCredential !== null) {
            return $this->resolvedCredential;
        }

        $credential = ServiceCredential::query()
            ->where('workspace_id', $this->workspace()->getKey())
            ->forPrefix($this->routeString('credential'))
            ->usable()
            ->first();

        if (! $credential instanceof ServiceCredential || ! $credential->hasScope(Scope::McpUse)) {
            throw new NotFoundHttpException('No such agent credential in this workspace.');
        }

        return $this->resolvedCredential = $credential;
    }
}

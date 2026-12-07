<?php

declare(strict_types=1);

namespace App\Http\Requests\Agents;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * GET /workspaces/{workspace}/agents: the Connected agents page. Every member may open it, since
 * every member may connect an agent; what it lists depends on the role
 * (App\Http\Controllers\Agents\ConnectedAgentsController).
 */
class ShowConnectedAgentsRequest extends WorkspaceScopedRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::View;
    }

    /** Whether the viewer manages the workspace's agents: everyone's connections and its credentials. */
    public function managesAgents(): bool
    {
        return $this->can(WorkspacePermission::Update);
    }
}

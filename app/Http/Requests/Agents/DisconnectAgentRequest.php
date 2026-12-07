<?php

declare(strict_types=1);

namespace App\Http\Requests\Agents;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Identity\OAuth\AgentConnection;
use App\Domain\Identity\OAuth\AgentConnections;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * DELETE /workspaces/{workspace}/agents/connections/{connection}: end one OAuth connection.
 *
 * A person may always disconnect their own. Owners and administrators (the `update` permission)
 * may disconnect anyone's in the workspace. Anyone else is refused with 403 for someone else's
 * connection, which they cannot see listed in the first place. A connection that is not live in
 * this workspace is a 404, whoever asks.
 */
class DisconnectAgentRequest extends WorkspaceScopedRequest
{
    private ?AgentConnection $resolvedConnection = null;

    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::View;
    }

    public function authorize(): bool
    {
        if (! parent::authorize()) {
            return false;
        }

        return $this->connection()->user_id === (int) $this->currentUser()->getKey() || $this->managesAgents();
    }

    /** Whether the viewer manages the workspace's agents: everyone's connections and its credentials. */
    public function managesAgents(): bool
    {
        return $this->can(WorkspacePermission::Update);
    }

    public function connection(): AgentConnection
    {
        return $this->resolvedConnection ??= app(AgentConnections::class)->find($this->workspace(), $this->routeString('connection'))
            ?? throw new NotFoundHttpException('No such connection in this workspace.');
    }
}

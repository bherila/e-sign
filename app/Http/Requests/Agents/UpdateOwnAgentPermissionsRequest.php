<?php

declare(strict_types=1);

namespace App\Http\Requests\Agents;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * PUT /workspaces/{workspace}/agents/permissions: a member sets their own agent permissions in
 * this workspace (App\Domain\Identity\Agents\AgentPermissions::setOwnChoices()), down, or back
 * up to the ceiling an owner or administrator set. Every member, for themselves only: there is
 * no member in the path, so nobody can name someone else's.
 */
class UpdateOwnAgentPermissionsRequest extends WorkspaceScopedRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::View;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'may_connect' => ['required_without:may_send', 'boolean'],
            'may_send' => ['required_without:may_connect', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'may_connect.required_without' => 'Say whether you may connect agents, whether your agents may send, or both.',
            'may_send.required_without' => 'Say whether you may connect agents, whether your agents may send, or both.',
        ];
    }

    /** Whether the viewer manages the workspace's agents: everyone's connections and its credentials. */
    public function managesAgents(): bool
    {
        return $this->can(WorkspacePermission::Update);
    }

    public function mayConnect(): ?bool
    {
        return $this->optionalBoolean('may_connect');
    }

    public function maySend(): ?bool
    {
        return $this->optionalBoolean('may_send');
    }

    private function optionalBoolean(string $key): ?bool
    {
        $validated = $this->validated();

        return array_key_exists($key, $validated) ? (bool) $validated[$key] : null;
    }
}

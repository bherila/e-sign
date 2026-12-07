<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * PUT /workspaces/{workspace}/settings/agents: "Agents may send envelopes", on or off. Owners
 * and administrators, like every other workspace setting.
 */
class UpdateAgentSettingsRequest extends WorkspaceScopedRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::Update;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'agents_may_send' => ['required', 'boolean'],
        ];
    }

    public function agentsMaySend(): bool
    {
        return (bool) $this->validated('agents_may_send');
    }
}

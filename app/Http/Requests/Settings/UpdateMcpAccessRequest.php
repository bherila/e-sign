<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * PUT /workspaces/{workspace}/settings/mcp: "MCP access", on or off. Owners and administrators,
 * like every other workspace setting.
 */
class UpdateMcpAccessRequest extends WorkspaceScopedRequest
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
            'mcp_enabled' => ['required', 'boolean'],
        ];
    }

    public function mcpEnabled(): bool
    {
        return (bool) $this->validated('mcp_enabled');
    }
}

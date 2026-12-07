<?php

declare(strict_types=1);

namespace App\Http\Requests\Agents;

/**
 * PUT /workspaces/{workspace}/agents/credentials/{credential}/send: whether a service credential
 * holding `mcp:use` is offered the MCP send tools (App\Domain\Identity\Agents\AgentPermissions::
 * setCredentialMaySend()). Owners and administrators, and the same credential lookup as the
 * revoke: inside this workspace, among the usable credentials the page lists.
 */
class UpdateAgentCredentialSendRequest extends RevokeAgentCredentialRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'may_send' => ['required', 'boolean'],
        ];
    }

    public function maySend(): bool
    {
        return (bool) $this->validated('may_send');
    }
}

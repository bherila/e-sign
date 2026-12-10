<?php

declare(strict_types=1);

namespace App\Http\Requests\Members;

/**
 * PUT /workspaces/{workspace}/members/{member}/agent-permissions: an owner or administrator sets
 * the ceilings of one member's agent permissions (App\Domain\Identity\Agents\AgentPermissions).
 * Either or both; one left out is left as it is.
 */
class UpdateMemberAgentPermissionsRequest extends WorkspaceMembersRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'connect_ceiling' => ['required_without:send_ceiling', 'boolean'],
            'send_ceiling' => ['required_without:connect_ceiling', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'connect_ceiling.required_without' => 'Say whether this member may connect agents, whether their agents may send, or both.',
            'send_ceiling.required_without' => 'Say whether this member may connect agents, whether their agents may send, or both.',
        ];
    }

    public function connectCeiling(): ?bool
    {
        return $this->optionalBoolean('connect_ceiling');
    }

    public function sendCeiling(): ?bool
    {
        return $this->optionalBoolean('send_ceiling');
    }

    private function optionalBoolean(string $key): ?bool
    {
        $validated = $this->validated();

        return array_key_exists($key, $validated) ? (bool) $validated[$key] : null;
    }
}

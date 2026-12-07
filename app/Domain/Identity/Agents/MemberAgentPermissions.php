<?php

declare(strict_types=1);

namespace App\Domain\Identity\Agents;

use App\Domain\Identity\Models\WorkspaceMembership;

/**
 * One person's agent permissions in one workspace (issue #249, docs/operations/
 * workspace-settings.md "Agent permissions"), as stored on their membership.
 *
 * Two permissions, each held twice:
 *
 * - **May connect agents**: whether the person may connect an agent to this workspace with OAuth
 *   (the consent screen, every token issued, and every call the agent makes).
 * - **Agents may send for them**: whether those agents may send an envelope, cancel one and
 *   resend an invitation, over MCP and REST.
 *
 * The ceiling is what an owner or administrator allows; the choice is the person's own, and only
 * narrows it. What applies is both together, so a choice left on never widens anything.
 */
final readonly class MemberAgentPermissions
{
    public function __construct(
        public bool $connectCeiling,
        public bool $connectChoice,
        public bool $sendCeiling,
        public bool $sendChoice,
    ) {}

    public static function of(WorkspaceMembership $membership): self
    {
        return new self(
            (bool) $membership->agent_connect_ceiling,
            (bool) $membership->agent_connect_choice,
            (bool) $membership->agent_send_ceiling,
            (bool) $membership->agent_send_choice,
        );
    }

    /** Whether the person may connect agents to the workspace now. */
    public function mayConnect(): bool
    {
        return $this->connectCeiling && $this->connectChoice;
    }

    /** Whether the person's agents may send, cancel and resend invitations for them now. */
    public function maySend(): bool
    {
        return $this->sendCeiling && $this->sendChoice;
    }

    /**
     * As recorded in the audit trail.
     *
     * @return array{connect_ceiling: bool, connect_choice: bool, send_ceiling: bool, send_choice: bool}
     */
    public function toAudit(): array
    {
        return [
            'connect_ceiling' => $this->connectCeiling,
            'connect_choice' => $this->connectChoice,
            'send_ceiling' => $this->sendCeiling,
            'send_choice' => $this->sendChoice,
        ];
    }

    /**
     * As the console's pages show it.
     *
     * @return array{connectCeiling: bool, connectChoice: bool, sendCeiling: bool, sendChoice: bool, mayConnect: bool, maySend: bool}
     */
    public function toArray(): array
    {
        return [
            'connectCeiling' => $this->connectCeiling,
            'connectChoice' => $this->connectChoice,
            'sendCeiling' => $this->sendCeiling,
            'sendChoice' => $this->sendChoice,
            'mayConnect' => $this->mayConnect(),
            'maySend' => $this->maySend(),
        ];
    }
}

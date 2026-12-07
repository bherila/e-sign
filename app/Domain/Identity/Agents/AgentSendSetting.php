<?php

declare(strict_types=1);

namespace App\Domain\Identity\Agents;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "Agents may send envelopes": the workspace setting that decides whether an agent connected
 * through the MCP endpoint may do what reaches a person — send an envelope, cancel one, resend
 * an invitation — or only prepare drafts that a person then sends from the console
 * (docs/api/mcp-v1.md, "Sending").
 *
 * Off by default, and off for every workspace that existed before it. It governs the MCP
 * surface only: a service credential calling the REST API directly is an integration a person
 * wrote and configured, and sends exactly as it always has.
 *
 * Authorization is the caller's (the `update` workspace permission, held by owners and
 * administrators, checked by the Form Request). Every change is audited with the value before
 * and after, so "who let agents send" has an answer.
 */
final readonly class AgentSendSetting
{
    public const AUDIT_ACTION = 'identity.workspace_agent_send_changed';

    public function __construct(private AuditRecorder $audit) {}

    /**
     * Read from the row, not from a model that may have been loaded before a change.
     *
     * @param  Workspace|int  $workspace  The workspace, or its key (a credential's `workspace_id`).
     */
    public function allows(Workspace|int $workspace): bool
    {
        $key = $workspace instanceof Workspace ? $workspace->getKey() : $workspace;

        return (bool) Workspace::query()->whereKey($key)->value('agents_may_send');
    }

    public function change(Workspace $workspace, User $user, bool $allowed): bool
    {
        return DB::transaction(function () use ($workspace, $user, $allowed): bool {
            /** @var Workspace $locked */
            $locked = Workspace::query()->whereKey($workspace->getKey())->lockForUpdate()->firstOrFail();
            $before = (bool) $locked->agents_may_send;

            if ($before === $allowed) {
                return $allowed;
            }

            $locked->agents_may_send = $allowed;
            $locked->save();
            $workspace->setAttribute('agents_may_send', $allowed);

            $this->audit->record(AuditActor::user($user), self::AUDIT_ACTION, $locked, [
                'workspace' => $locked->public_id,
                'from' => $before,
                'to' => $allowed,
            ]);

            return $allowed;
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Identity\Agents;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Domain\Identity\OAuth\AgentConnections;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one place agent permissions change (issue #249, docs/operations/workspace-settings.md
 * "Agent permissions").
 *
 * For a person ({@see MemberAgentPermissions}): owners and administrators set each member's
 * ceilings, on the members page; each person sets their own choices, on the Connected agents
 * page, and can turn each down or back up to its ceiling, never above it. Nobody else changes
 * either.
 *
 * For a service credential, the workspace's own integration rather than a person: whether its
 * MCP send tools are offered (`mcp_may_send`), set by owners and administrators on the Connected
 * agents page (authorized by the Form Request, as every other workspace setting is). Its REST
 * access stays what its scopes allow.
 *
 * When a change leaves a person unable to connect agents, every connection their agents hold in
 * the workspace is ended in the same transaction ({@see AgentConnections::disconnectPerson()}),
 * under the lock on their membership row that every token issue also takes, so nothing issued
 * in between survives. Every change is audited once, with who made it, whose it was, and the
 * values before and after; a change that changes nothing writes nothing.
 */
final readonly class AgentPermissions
{
    public const MEMBER_ACTION = 'identity.member_agent_permissions_changed';

    public const CREDENTIAL_ACTION = 'identity.service_credential_mcp_send_changed';

    public function __construct(
        private AuditRecorder $audit,
        private AgentConnections $connections,
    ) {}

    /**
     * An owner or administrator sets a member's ceilings. Null leaves one as it is.
     *
     * Locks as App\Domain\Identity\Services\WorkspaceMembers does, in the same order (the
     * workspace's owner rows, then the actor's and the member's rows by id), and reads the
     * actor's role under that lock, so an actor demoted meanwhile cannot finish the change. Only an
     * owner changes an owner's ceilings, as only an owner changes an owner's role.
     *
     * @throws AgentPermissionRefused
     */
    public function setCeilings(Workspace $workspace, User $actor, WorkspaceMembership $member, ?bool $connect, ?bool $send): MemberAgentPermissions
    {
        return DB::transaction(function () use ($workspace, $actor, $member, $connect, $send): MemberAgentPermissions {
            WorkspaceMembership::query()
                ->where('workspace_id', $workspace->getKey())
                ->where('role', WorkspaceRole::Owner->value)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var Collection<int, WorkspaceMembership> $rows */
            $rows = WorkspaceMembership::query()
                ->where('workspace_id', $workspace->getKey())
                ->where(static fn ($query) => $query->where('user_id', $actor->getKey())->orWhere('id', $member->getKey()))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $actorRole = $rows->firstWhere('user_id', $actor->getKey())?->role;
            $locked = $rows->firstWhere('id', $member->getKey());

            if (! $actorRole?->can(WorkspacePermission::ManageMembers) || ! $locked instanceof WorkspaceMembership) {
                throw AgentPermissionRefused::notPermitted();
            }

            // As with roles, an owner's membership is an owner's to change.
            if ($locked->role === WorkspaceRole::Owner && $actorRole !== WorkspaceRole::Owner) {
                throw AgentPermissionRefused::ownerOnly();
            }

            return $this->apply($workspace, $actor, $locked, array_filter([
                'agent_connect_ceiling' => $connect,
                'agent_send_ceiling' => $send,
            ], static fn (?bool $value): bool => $value !== null));
        });
    }

    /**
     * A person sets their own choices in a workspace they belong to. Null leaves one as it is.
     * Turning one on is refused while its ceiling is off: a choice never reaches above it.
     *
     * @throws AgentPermissionRefused
     */
    public function setOwnChoices(Workspace $workspace, User $person, ?bool $connect, ?bool $send): MemberAgentPermissions
    {
        return DB::transaction(function () use ($workspace, $person, $connect, $send): MemberAgentPermissions {
            $locked = WorkspaceMembership::query()
                ->where('workspace_id', $workspace->getKey())
                ->where('user_id', $person->getKey())
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof WorkspaceMembership) {
                throw AgentPermissionRefused::notPermitted();
            }

            $current = $locked->agentPermissions();

            if (($connect === true && ! $current->connectCeiling) || ($send === true && ! $current->sendCeiling)) {
                throw AgentPermissionRefused::aboveCeiling();
            }

            return $this->apply($workspace, $person, $locked, array_filter([
                'agent_connect_choice' => $connect,
                'agent_send_choice' => $send,
            ], static fn (?bool $value): bool => $value !== null));
        });
    }

    /** An owner or administrator decides whether a service credential's MCP send tools are offered. */
    public function setCredentialMaySend(ServiceCredential $credential, User $actor, bool $maySend): bool
    {
        return DB::transaction(function () use ($credential, $actor, $maySend): bool {
            /** @var ServiceCredential $locked */
            $locked = ServiceCredential::query()->whereKey($credential->getKey())->lockForUpdate()->firstOrFail();
            $before = (bool) $locked->mcp_may_send;

            if ($before === $maySend) {
                return $maySend;
            }

            $locked->forceFill(['mcp_may_send' => $maySend])->save();
            $credential->setAttribute('mcp_may_send', $maySend);

            $this->audit->record(AuditActor::user($actor), self::CREDENTIAL_ACTION, $locked, [
                'workspace_id' => $locked->workspace_id,
                'credential_prefix' => $locked->prefix,
                'label' => $locked->label,
                'from' => $before,
                'to' => $maySend,
            ]);

            return $maySend;
        });
    }

    /**
     * @param  array<string, bool>  $changes  Column => value, on the locked row.
     */
    private function apply(Workspace $workspace, User $actor, WorkspaceMembership $locked, array $changes): MemberAgentPermissions
    {
        $before = $locked->agentPermissions();

        $locked->forceFill($changes);

        if (! $locked->isDirty()) {
            return $before;
        }

        $locked->save();
        $after = $locked->agentPermissions();
        $ended = ['connections' => 0, 'access_tokens' => 0];

        if ($before->mayConnect() && ! $after->mayConnect()) {
            $person = User::query()->whereKey($locked->user_id)->first();

            if ($person instanceof User) {
                $ended = $this->connections->disconnectPerson($workspace, $person);
            }
        }

        $this->audit->record(AuditActor::user($actor), self::MEMBER_ACTION, $workspace, [
            'workspace' => $workspace->public_id,
            'member' => $locked->public_id,
            'user_id' => $locked->user_id,
            'own' => (int) $actor->getKey() === (int) $locked->user_id,
            'from' => $before->toAudit(),
            'to' => $after->toAudit(),
        ] + ($ended['connections'] > 0 || $ended['access_tokens'] > 0 ? [
            'agent_connections_disconnected' => $ended['connections'],
            'access_tokens_revoked' => $ended['access_tokens'],
        ] : []));

        return $after;
    }
}

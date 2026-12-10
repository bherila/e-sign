<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Models\User;

/**
 * The workspaces a person may connect an agent to, for the consent screen's picker: every
 * live workspace they are a member of, with their role there, since the role is the most the
 * agent will be able to do, and whether their agent permissions there let them connect one
 * (App\Domain\Identity\Agents\MemberAgentPermissions). A workspace they may not connect to is
 * shown, so the person can see why, and cannot be chosen.
 */
final class AgentWorkspaceChoices
{
    /**
     * @return list<array{id: string, name: string, role: string, role_description: string, may_connect: bool}>
     */
    public function for(User $person): array
    {
        return WorkspaceMembership::query()
            ->where('user_id', $person->getKey())
            ->whereHas('workspace')
            ->with('workspace')
            ->get()
            ->filter(static fn (WorkspaceMembership $membership): bool => $membership->workspace instanceof Workspace)
            ->sortBy(static fn (WorkspaceMembership $membership): string => mb_strtolower((string) $membership->workspace?->name))
            ->map(static fn (WorkspaceMembership $membership): array => [
                'id' => (string) $membership->workspace?->public_id,
                'name' => (string) $membership->workspace?->name,
                'role' => $membership->role->label(),
                'role_description' => $membership->role->description(),
                'may_connect' => $membership->agentPermissions()->mayConnect(),
            ])
            ->values()
            ->all();
    }

    /** The workspace with this public id, if the person is a member of it. */
    public function find(User $person, string $publicId): ?Workspace
    {
        if ($publicId === '') {
            return null;
        }

        return Workspace::query()
            ->whereMemberOf($person)
            ->where('public_id', $publicId)
            ->first();
    }

    /** Whether any of the person's workspaces lets them connect an agent. */
    public function mayConnectAny(User $person): bool
    {
        foreach ($this->for($person) as $choice) {
            if ($choice['may_connect']) {
                return true;
            }
        }

        return false;
    }

    /** Whether the person's agent permissions in this workspace let them connect an agent now. */
    public function mayConnect(User $person, Workspace $workspace): bool
    {
        return (bool) WorkspaceMembership::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $person->getKey())
            ->first()
            ?->agentPermissions()
            ->mayConnect();
    }

    /** The person's only workspace, when they have exactly one. */
    public function sole(User $person): ?Workspace
    {
        $workspaces = Workspace::query()->whereMemberOf($person)->limit(2)->get();

        return $workspaces->count() === 1 ? $workspaces->first() : null;
    }
}

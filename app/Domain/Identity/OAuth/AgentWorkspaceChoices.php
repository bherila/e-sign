<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Models\User;

/**
 * The workspaces a person may connect an agent to, for the consent screen's picker: every
 * live workspace they are a member of, with their role there, since the role is the most the
 * agent will be able to do.
 */
final class AgentWorkspaceChoices
{
    /**
     * @return list<array{id: string, name: string, role: string, role_description: string}>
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

    /** The person's only workspace, when they have exactly one. */
    public function sole(User $person): ?Workspace
    {
        $workspaces = Workspace::query()->whereMemberOf($person)->limit(2)->get();

        return $workspaces->count() === 1 ? $workspaces->first() : null;
    }
}

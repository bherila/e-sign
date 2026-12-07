<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use Laravel\Passport\Passport;

/**
 * The OAuth credentials a person's agents hold for one workspace.
 */
final class AgentTokens
{
    /**
     * Revoke every authorization code, access token and refresh token this person holds for
     * this workspace, leaving their other workspaces' alone. Called when they are removed from
     * it (App\Domain\Identity\Services\WorkspaceMembers::remove()), so rejoining later does not
     * revive an old connection: the person consents again.
     *
     * Every use already re-checks membership, so this is what makes the end durable rather
     * than what makes it immediate.
     *
     * @return int Access tokens revoked.
     */
    public function revokeFor(User $person, Workspace $workspace): int
    {
        $tokenIds = Passport::token()->newQuery()
            ->where('user_id', $person->getKey())
            ->where('workspace_id', $workspace->getKey())
            ->pluck('id');

        Passport::refreshToken()->newQuery()
            ->where('workspace_id', $workspace->getKey())
            ->where(static function ($query) use ($tokenIds, $person): void {
                $query->whereIn('access_token_id', $tokenIds)
                    ->orWhere('provider_user_id', (string) $person->getKey());
            })
            ->update(['revoked' => true]);

        Passport::authCode()->newQuery()
            ->where('user_id', $person->getKey())
            ->where('workspace_id', $workspace->getKey())
            ->update(['revoked' => true]);

        return Passport::token()->newQuery()
            ->whereIn('id', $tokenIds)
            ->update(['revoked' => true]);
    }
}

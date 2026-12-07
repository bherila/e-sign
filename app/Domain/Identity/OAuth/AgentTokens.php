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
        $revoked = $this->revoke($person, $workspace, null);

        // The console's record of those connections goes with them (App\Domain\Identity\OAuth\
        // AgentConnections); rejoining and consenting again starts a new one.
        AgentConnection::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('user_id', $person->getKey())
            ->delete();

        return $revoked;
    }

    /**
     * Revoke what every one of this person's clients holds for this workspace, keeping the
     * console's record of each connection: the person's agent permissions no longer let them
     * connect agents here ({@see AgentConnections::disconnectPerson()}), which marks those
     * records disconnected rather than forgetting them.
     *
     * @return int Access tokens revoked that were not already.
     */
    public function revokeEveryClientFor(User $person, Workspace $workspace): int
    {
        return $this->revoke($person, $workspace, null);
    }

    /**
     * Revoke what this person's one client holds for this workspace: the "Disconnect" of the
     * Connected agents page ({@see AgentConnections::disconnect()}). The same client's
     * connections to the person's other workspaces, and other clients, are left alone.
     *
     * @return int Access tokens revoked that were not already.
     */
    public function revokeForClient(User $person, Workspace $workspace, string $clientId): int
    {
        return $this->revoke($person, $workspace, $clientId);
    }

    private function revoke(User $person, Workspace $workspace, ?string $clientId): int
    {
        $tokenIds = Passport::token()->newQuery()
            ->where('user_id', $person->getKey())
            ->where('workspace_id', $workspace->getKey())
            ->when($clientId !== null, static fn ($query) => $query->where('client_id', $clientId))
            ->pluck('id');

        Passport::refreshToken()->newQuery()
            ->where('workspace_id', $workspace->getKey())
            ->where(static function ($query) use ($tokenIds, $person, $clientId): void {
                $query->whereIn('access_token_id', $tokenIds)
                    ->orWhere(static function ($orphan) use ($person, $clientId): void {
                        // A refresh token whose access row was purged, by its own owner record.
                        $orphan->where('provider_user_id', (string) $person->getKey());

                        if ($clientId !== null) {
                            $orphan->where('client_id', $clientId);
                        }
                    });
            })
            ->update(['revoked' => true]);

        Passport::authCode()->newQuery()
            ->where('user_id', $person->getKey())
            ->where('workspace_id', $workspace->getKey())
            ->when($clientId !== null, static fn ($query) => $query->where('client_id', $clientId))
            ->update(['revoked' => true]);

        return Passport::token()->newQuery()
            ->whereIn('id', $tokenIds)
            ->where('revoked', false)
            ->update(['revoked' => true]);
    }
}

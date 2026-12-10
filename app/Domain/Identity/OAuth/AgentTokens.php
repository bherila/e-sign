<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use Laravel\Passport\Passport;

/**
 * The OAuth credentials a person's agents hold for one workspace. Revoking them is half of
 * ending a connection; {@see AgentConnections} does the other half, advancing the connection's
 * generation in the same transaction, and is the only caller.
 */
final class AgentTokens
{
    /**
     * Revoke every authorization code, access token and refresh token this person's clients hold
     * for this workspace, leaving their other workspaces' alone: the person was removed from it
     * ({@see AgentConnections::removeMember()}) or their agent permissions no longer let them
     * connect agents here ({@see AgentConnections::disconnectPerson()}). Both keep the console's
     * record of each connection, and advance its generation, rather than forgetting it.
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

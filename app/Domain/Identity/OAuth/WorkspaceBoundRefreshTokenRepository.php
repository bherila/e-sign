<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use BWH\Auth\OAuth\Server\ResourceRefreshTokenRepository;
use Illuminate\Database\Eloquent\Model;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;

/**
 * Refresh tokens that carry their grant's workspace and connection generation
 * ({@see OAuthWorkspaceBinding}), on their own row so both survive the purge of their access
 * token, and a renewal that is refused, without consuming the refresh token, once the person no
 * longer belongs to the workspace or the connection has been ended since the grant.
 */
class WorkspaceBoundRefreshTokenRepository extends ResourceRefreshTokenRepository
{
    protected function persistResourceRefreshToken(
        RefreshTokenEntityInterface $refreshTokenEntity,
        ?string $resource,
        bool $hasResourceColumn,
    ): void {
        $binding = app(OAuthWorkspaceBinding::class);
        $workspaceId = $binding->workspaceIdOrFail();
        $accessToken = $refreshTokenEntity->getAccessToken();
        $userId = $accessToken->getUserIdentifier();

        if ($userId === null || $userId === '') {
            parent::persistResourceRefreshToken($refreshTokenEntity, $resource, $hasResourceColumn);

            Passport::refreshToken()->newQuery()
                ->whereKey($refreshTokenEntity->getIdentifier())
                ->update(['workspace_id' => $workspaceId]);

            return;
        }

        $clientId = (string) $accessToken->getClient()->getIdentifier();
        $generation = $binding->generationFor($userId, $clientId);

        // Under the connection's lock and generation: an end after this request's access token
        // was stored must not leave it a refresh token to renew with
        // (AgentConnections::issueRefreshToken()).
        app(AgentConnections::class)->issueRefreshToken(
            $workspaceId,
            $userId,
            $clientId,
            $generation,
            $accessToken->getIdentifier(),
            function () use ($refreshTokenEntity, $resource, $hasResourceColumn, $workspaceId, $generation): void {
                parent::persistResourceRefreshToken($refreshTokenEntity, $resource, $hasResourceColumn);

                Passport::refreshToken()->newQuery()
                    ->whereKey($refreshTokenEntity->getIdentifier())
                    ->update(['workspace_id' => $workspaceId, 'agent_connection_generation' => $generation]);
            },
        );
    }

    protected function isApplicationRefreshTokenRevoked(string $tokenId): bool
    {
        $refreshToken = Passport::refreshToken()->newQuery()->whereKey($tokenId)->first();

        if (! $refreshToken instanceof Model) {
            return true;
        }

        return ! app(OAuthWorkspaceBinding::class)->bindStored(
            $refreshToken->getAttribute('workspace_id'),
            $this->ownerId($refreshToken),
            $this->clientId($refreshToken),
            $refreshToken->getAttribute('agent_connection_generation'),
        );
    }

    /** The owner as the refresh row records it, else as its (possibly purged) access token does. */
    private function ownerId(Model $refreshToken): mixed
    {
        $owner = $refreshToken->getAttribute('provider_user_id');

        if ($owner !== null && $owner !== '') {
            return $owner;
        }

        return Passport::token()->newQuery()
            ->whereKey($refreshToken->getAttribute('access_token_id'))
            ->value('user_id');
    }

    /** The client as the refresh row records it, else as its (possibly purged) access token does. */
    private function clientId(Model $refreshToken): mixed
    {
        $client = $refreshToken->getAttribute('client_id');

        if ($client !== null && $client !== '') {
            return (string) $client;
        }

        $client = Passport::token()->newQuery()
            ->whereKey($refreshToken->getAttribute('access_token_id'))
            ->value('client_id');

        return $client === null ? null : (string) $client;
    }
}

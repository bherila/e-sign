<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use BWH\Auth\OAuth\Server\ResourceRefreshTokenRepository;
use Illuminate\Database\Eloquent\Model;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;

/**
 * Refresh tokens that carry their grant's workspace ({@see OAuthWorkspaceBinding}), and a
 * renewal that is refused, without consuming the refresh token, once the person no longer
 * belongs to it.
 */
class WorkspaceBoundRefreshTokenRepository extends ResourceRefreshTokenRepository
{
    protected function persistResourceRefreshToken(
        RefreshTokenEntityInterface $refreshTokenEntity,
        ?string $resource,
        bool $hasResourceColumn,
    ): void {
        $workspaceId = app(OAuthWorkspaceBinding::class)->workspaceIdOrFail();
        $accessToken = $refreshTokenEntity->getAccessToken();
        $userId = $accessToken->getUserIdentifier();

        $persist = function () use ($refreshTokenEntity, $resource, $hasResourceColumn, $workspaceId): void {
            parent::persistResourceRefreshToken($refreshTokenEntity, $resource, $hasResourceColumn);

            Passport::refreshToken()->newQuery()
                ->whereKey($refreshTokenEntity->getIdentifier())
                ->update(['workspace_id' => $workspaceId]);
        };

        if ($userId === null || $userId === '') {
            $persist();

            return;
        }

        // Under the connection's lock: a disconnect after this request's access token was stored
        // must not leave it a refresh token to renew with (AgentConnections::issueRefreshToken()).
        app(AgentConnections::class)->issueRefreshToken(
            $workspaceId,
            $userId,
            (string) $accessToken->getClient()->getIdentifier(),
            $persist,
        );
    }

    protected function isApplicationRefreshTokenRevoked(string $tokenId): bool
    {
        $refreshToken = Passport::refreshToken()->newQuery()->whereKey($tokenId)->first();

        if (! $refreshToken instanceof Model) {
            return true;
        }

        $workspace = OAuthWorkspaceBinding::memberWorkspace(
            $refreshToken->getAttribute('workspace_id'),
            $this->ownerId($refreshToken),
        );

        if ($workspace === null) {
            return true;
        }

        app(OAuthWorkspaceBinding::class)->set($workspace);

        return false;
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
}

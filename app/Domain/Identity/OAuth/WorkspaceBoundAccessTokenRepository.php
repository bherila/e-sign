<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use BWH\Auth\OAuth\Server\OAuthResourceIndicator;
use BWH\Auth\OAuth\Server\ResourceAccessTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;

/**
 * Access tokens that carry the workspace of the grant they were minted from
 * ({@see OAuthWorkspaceBinding}): the code's at exchange, the refresh token's at renewal.
 * App\Http\Middleware\AuthenticateApiCaller reads it from this row on every request.
 *
 * Each one also keeps the console's record of the connection current, and is issued under that
 * connection's lock so a disconnect that lands while a token request is in flight sticks
 * ({@see AgentConnections::issueAccessToken()}).
 */
class WorkspaceBoundAccessTokenRepository extends ResourceAccessTokenRepository
{
    protected function persistResourceAccessToken(
        AccessTokenEntityInterface $accessTokenEntity,
        ?string $resource,
        bool $hasResourceColumn,
    ): void {
        $workspaceId = app(OAuthWorkspaceBinding::class)->workspaceIdOrFail();
        $userId = $accessTokenEntity->getUserIdentifier();

        $persist = function () use ($accessTokenEntity, $resource, $hasResourceColumn, $workspaceId): void {
            parent::persistResourceAccessToken($accessTokenEntity, $resource, $hasResourceColumn);

            Passport::token()->newQuery()
                ->whereKey($accessTokenEntity->getIdentifier())
                ->update(['workspace_id' => $workspaceId]);
        };

        if ($userId === null || $userId === '') {
            $persist();

            return;
        }

        // Under the connection's lock, so a disconnect cannot interleave with this issue.
        app(AgentConnections::class)->issueAccessToken(
            $workspaceId,
            $userId,
            (string) $accessTokenEntity->getClient()->getIdentifier(),
            OAuthResourceIndicator::nameFor($resource),
            array_values(array_map(
                static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(),
                $accessTokenEntity->getScopes(),
            )),
            $persist,
        );
    }
}

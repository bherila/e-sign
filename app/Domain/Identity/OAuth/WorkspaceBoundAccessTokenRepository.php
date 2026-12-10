<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use BWH\Auth\OAuth\Server\OAuthResourceIndicator;
use BWH\Auth\OAuth\Server\ResourceAccessTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;

/**
 * Access tokens that carry the workspace and connection generation of the grant they were
 * minted from ({@see OAuthWorkspaceBinding}): the code's at exchange, the refresh token's at
 * renewal. App\Http\Middleware\AuthenticateApiCaller reads both from this row on every request.
 *
 * Each one also keeps the console's record of the connection current, and is issued under that
 * connection's lock, only while its generation is still the connection's, so an end that lands
 * while a token request is in flight sticks ({@see AgentConnections::issueAccessToken()}).
 */
class WorkspaceBoundAccessTokenRepository extends ResourceAccessTokenRepository
{
    protected function persistResourceAccessToken(
        AccessTokenEntityInterface $accessTokenEntity,
        ?string $resource,
        bool $hasResourceColumn,
    ): void {
        $binding = app(OAuthWorkspaceBinding::class);
        $workspaceId = $binding->workspaceIdOrFail();
        $userId = $accessTokenEntity->getUserIdentifier();

        if ($userId === null || $userId === '') {
            parent::persistResourceAccessToken($accessTokenEntity, $resource, $hasResourceColumn);

            Passport::token()->newQuery()
                ->whereKey($accessTokenEntity->getIdentifier())
                ->update(['workspace_id' => $workspaceId]);

            return;
        }

        $clientId = (string) $accessTokenEntity->getClient()->getIdentifier();
        $generation = $binding->generationFor($userId, $clientId);

        // Under the connection's lock, so an end cannot interleave with this issue.
        app(AgentConnections::class)->issueAccessToken(
            $workspaceId,
            $userId,
            $clientId,
            $generation,
            OAuthResourceIndicator::nameFor($resource),
            array_values(array_map(
                static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(),
                $accessTokenEntity->getScopes(),
            )),
            function () use ($accessTokenEntity, $resource, $hasResourceColumn, $workspaceId, $generation): void {
                parent::persistResourceAccessToken($accessTokenEntity, $resource, $hasResourceColumn);

                Passport::token()->newQuery()
                    ->whereKey($accessTokenEntity->getIdentifier())
                    ->update(['workspace_id' => $workspaceId, 'agent_connection_generation' => $generation]);
            },
        );
    }
}

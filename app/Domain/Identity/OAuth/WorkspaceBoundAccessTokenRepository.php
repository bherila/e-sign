<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use BWH\Auth\OAuth\Server\ResourceAccessTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;

/**
 * Access tokens that carry the workspace of the grant they were minted from
 * ({@see OAuthWorkspaceBinding}): the code's at exchange, the refresh token's at renewal.
 * App\Http\Middleware\AuthenticateApiCaller reads it from this row on every request.
 */
class WorkspaceBoundAccessTokenRepository extends ResourceAccessTokenRepository
{
    protected function persistResourceAccessToken(
        AccessTokenEntityInterface $accessTokenEntity,
        ?string $resource,
        bool $hasResourceColumn,
    ): void {
        $workspaceId = app(OAuthWorkspaceBinding::class)->workspaceIdOrFail();

        parent::persistResourceAccessToken($accessTokenEntity, $resource, $hasResourceColumn);

        Passport::token()->newQuery()
            ->whereKey($accessTokenEntity->getIdentifier())
            ->update(['workspace_id' => $workspaceId]);
    }
}

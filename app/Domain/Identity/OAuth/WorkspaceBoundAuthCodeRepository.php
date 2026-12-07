<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use BWH\Auth\OAuth\Server\ResourceAuthCodeRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;

/**
 * Authorization codes that carry the workspace the person chose ({@see OAuthWorkspaceBinding}).
 *
 * Everything else — resource binding, PKCE, the credential-owner policy — is the auth
 * package's and runs first; these hooks only add the workspace and refuse a code without one.
 */
class WorkspaceBoundAuthCodeRepository extends ResourceAuthCodeRepository
{
    /**
     * @param  list<string>  $scopeIdentifiers
     */
    protected function persistResourceAuthCode(
        AuthCodeEntityInterface $authCodeEntity,
        ?string $resource,
        bool $hasResourceColumn,
        array $scopeIdentifiers,
    ): void {
        $workspaceId = app(OAuthWorkspaceBinding::class)->workspaceIdOrFail();

        parent::persistResourceAuthCode($authCodeEntity, $resource, $hasResourceColumn, $scopeIdentifiers);

        Passport::authCode()->newQuery()
            ->whereKey($authCodeEntity->getIdentifier())
            ->update(['workspace_id' => $workspaceId]);
    }

    /** The code's workspace, while the person still belongs to it, becomes the token's. */
    protected function isApplicationAuthCodeRevoked(string $codeId): bool
    {
        $code = Passport::authCode()->newQuery()->whereKey($codeId)->first();
        $workspace = OAuthWorkspaceBinding::memberWorkspace(
            $code?->getAttribute('workspace_id'),
            $code?->getAttribute('user_id'),
        );

        if ($workspace === null) {
            return true;
        }

        app(OAuthWorkspaceBinding::class)->set($workspace);
        app(OAuthWorkspaceBinding::class)->exchangingCode($codeId);

        return false;
    }
}

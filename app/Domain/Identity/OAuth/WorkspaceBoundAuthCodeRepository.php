<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use BWH\Auth\OAuth\Server\ResourceAuthCodeRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;

/**
 * Authorization codes that carry the workspace the person chose and the connection generation
 * their approval captured ({@see OAuthWorkspaceBinding}).
 *
 * Everything else — resource binding, PKCE, the credential-owner policy — is the auth
 * package's and runs first; these hooks only add the workspace and generation, stored in the
 * same transaction as the code, under the connection's lock and only while that generation is
 * still current ({@see AgentConnections::issueAuthCode()}), and refuse a code without them.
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
        $binding = app(OAuthWorkspaceBinding::class);
        $workspaceId = $binding->workspaceIdOrFail();
        $userId = (string) $authCodeEntity->getUserIdentifier();
        $clientId = (string) $authCodeEntity->getClient()->getIdentifier();
        $generation = $binding->generationFor($userId, $clientId);

        app(AgentConnections::class)->issueAuthCode($workspaceId, $userId, $clientId, $generation, function () use ($authCodeEntity, $resource, $hasResourceColumn, $scopeIdentifiers, $workspaceId, $generation): void {
            parent::persistResourceAuthCode($authCodeEntity, $resource, $hasResourceColumn, $scopeIdentifiers);

            Passport::authCode()->newQuery()
                ->whereKey($authCodeEntity->getIdentifier())
                ->update(['workspace_id' => $workspaceId, 'agent_connection_generation' => $generation]);
        });
    }

    /**
     * The code's workspace and generation, while the person still belongs to it and the
     * generation is still the connection's, become the token's.
     */
    protected function isApplicationAuthCodeRevoked(string $codeId): bool
    {
        $code = Passport::authCode()->newQuery()->whereKey($codeId)->first();
        $binding = app(OAuthWorkspaceBinding::class);

        if ($code === null || ! $binding->bindStored(
            $code->getAttribute('workspace_id'),
            $code->getAttribute('user_id'),
            $code->getAttribute('client_id'),
            $code->getAttribute('agent_connection_generation'),
        )) {
            return true;
        }

        $binding->exchangingCode($codeId);

        return false;
    }
}

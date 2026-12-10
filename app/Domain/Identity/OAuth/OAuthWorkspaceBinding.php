<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use League\OAuth2\Server\Exception\OAuthServerException;
use RuntimeException;

/**
 * Carries the one workspace an OAuth grant is for, and the connection generation it was granted
 * under, from where they were decided to where they are written, within one request.
 *
 * The workspace is chosen once, by the person, on the consent screen
 * (App\Http\Middleware\OAuth\PrepareAgentAuthorization), and the generation is captured once,
 * when the approval is accepted (App\Http\Controllers\OAuth\AgentApproveAuthorizationController,
 * {@see AgentConnections::captureConsent()}). From then on both are copied, never chosen or
 * read afresh: the authorization code records them, the token request reads them back from the
 * code it exchanges, and a refresh reads them back from the refresh token it consumes
 * ({@see WorkspaceBoundAuthCodeRepository}, {@see WorkspaceBoundRefreshTokenRepository}). Each
 * read re-checks that the person is still a member, and every write compares the generation
 * with the connection's under its lock, so a credential descended from a connection that has
 * since been ended is never issued, whatever happened after the end. Nothing here takes a
 * workspace or a generation from a client's request.
 *
 * Scoped to the request; every write that finds it empty refuses rather than issue a
 * credential with no workspace or generation.
 */
final class OAuthWorkspaceBinding
{
    private ?int $workspaceId = null;

    /** The person, client and generation the grant was captured for, once known. */
    private ?string $userId = null;

    private ?string $clientId = null;

    private ?int $generation = null;

    /** The authorization code this request is exchanging, once validated. */
    private ?string $authCodeId = null;

    /**
     * Bind the grant's workspace, before its generation is known (the consent form's choice);
     * whatever an earlier grant in this scope captured is forgotten.
     */
    public function set(Workspace $workspace): void
    {
        $this->workspaceId = (int) $workspace->getKey();
        $this->userId = null;
        $this->clientId = null;
        $this->generation = null;
        $this->authCodeId = null;
    }

    /**
     * Bind the whole grant: its workspace, person, client and the connection generation it was
     * issued under, as captured at consent or read back from the stored credential.
     */
    public function bind(Workspace $workspace, int|string $userId, string $clientId, int $generation): void
    {
        $this->set($workspace);
        $this->userId = (string) $userId;
        $this->clientId = $clientId;
        $this->generation = $generation;
    }

    /**
     * The authorization code this token request exchanges, as {@see WorkspaceBoundAuthCodeRepository}
     * validated it; null for a refresh. {@see AgentConnections} reads it to tell a fresh consent,
     * which may reopen a disconnected connection, from a renewal, which may not.
     */
    public function exchangingCode(string $codeId): void
    {
        $this->authCodeId = $codeId;
    }

    public function authCodeId(): ?string
    {
        return $this->authCodeId;
    }

    public function workspaceIdOrFail(): int
    {
        return $this->workspaceId ?? throw new RuntimeException(
            'No workspace is bound to this OAuth grant; refusing to issue a credential without one.'
        );
    }

    /**
     * The generation this person's credential for this client is issued under. Refused when
     * none was captured, or it was captured for another person or client: a credential is
     * only ever stamped with the generation of the grant it descends from.
     *
     * @throws OAuthServerException
     */
    public function generationFor(int|string $userId, string $clientId): int
    {
        if ($this->generation === null || $this->userId !== (string) $userId || $this->clientId !== $clientId) {
            throw OAuthServerException::invalidGrant('This authorization is not bound to a current connection. Connect the agent again.');
        }

        return $this->generation;
    }

    /**
     * The live workspace this person belongs to and may connect agents to, for a stored binding;
     * null when either is gone (the workspace deleted, the person removed) or the person's agent
     * permissions there no longer let them connect agents (App\Domain\Identity\Agents\
     * MemberAgentPermissions), so a code is not exchanged and a refresh token does not renew.
     */
    public static function memberWorkspace(mixed $workspaceId, mixed $userId): ?Workspace
    {
        if (! is_numeric($workspaceId) || ! is_numeric($userId)) {
            return null;
        }

        $workspace = Workspace::query()->whereKey((int) $workspaceId)->first();
        $user = User::query()->whereKey((int) $userId)->first();

        if (! $workspace instanceof Workspace || ! $user instanceof User) {
            return null;
        }

        $membership = $workspace->membershipFor($user);

        return $membership !== null && $membership->agentPermissions()->mayConnect() ? $workspace : null;
    }

    /**
     * Bind a stored credential's grant when it is still current: its person is a member who may
     * connect, and the generation it records is still its connection's. False, binding nothing,
     * otherwise, including for a credential with no generation at all, which no release that
     * records generations issues.
     */
    public function bindStored(mixed $workspaceId, mixed $userId, mixed $clientId, mixed $generation): bool
    {
        $workspace = self::memberWorkspace($workspaceId, $userId);

        if ($workspace === null || ! is_string($clientId) || $clientId === '' || ! is_numeric($generation)) {
            return false;
        }

        $current = AgentConnections::currentGeneration((int) $workspace->getKey(), (int) $userId, $clientId);

        if ($current === null || $current !== (int) $generation) {
            return false;
        }

        $this->bind($workspace, (int) $userId, $clientId, (int) $generation);

        return true;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use RuntimeException;

/**
 * Carries the one workspace an OAuth grant is for, from where it was decided to where it is
 * written, within one request.
 *
 * The workspace is chosen once, by the person, on the consent screen
 * (App\Http\Middleware\OAuth\PrepareAgentAuthorization). From then on it is copied, never
 * chosen again: the authorization code records it, the token request reads it back from the
 * code it exchanges, and a refresh reads it back from the refresh token it consumes
 * ({@see WorkspaceBoundAuthCodeRepository}, {@see WorkspaceBoundRefreshTokenRepository}). Each
 * read re-checks that the person is still a member, so a removed member's agent cannot even
 * renew. Nothing here takes a workspace from a client's request.
 *
 * Scoped to the request; every write that finds it empty refuses rather than issue a
 * credential with no workspace.
 */
final class OAuthWorkspaceBinding
{
    private ?int $workspaceId = null;

    /** The authorization code this request is exchanging, once validated. */
    private ?string $authCodeId = null;

    /** Bind the grant's workspace; whatever code an earlier grant in this scope exchanged is forgotten. */
    public function set(Workspace $workspace): void
    {
        $this->workspaceId = (int) $workspace->getKey();
        $this->authCodeId = null;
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
}

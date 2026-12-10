<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Identity\Enums\WorkspaceRole;

/**
 * The most an agent acting for a person may do in a workspace: the scopes that person's role
 * there allows.
 *
 * An OAuth token says what a person agreed to let a client do; their membership says what the
 * person may do at all. Every call is allowed the intersection
 * ({@see self::effective()}), worked out from the membership as it is at that moment, so a role
 * change or a removal takes effect on the next call with no token to revoke or reissue.
 *
 * This is the one place the role-to-scope map lives. It is written in terms of
 * {@see WorkspacePermission}, the same permissions the web console checks, so an agent can
 * never reach something its person could not reach by hand:
 *
 * | Permission        | Scopes it allows                                                    |
 * |-------------------|---------------------------------------------------------------------|
 * | `view`            | `mcp:use`, `envelopes:read`, `templates:read`, `contracts:read`     |
 * | `createEnvelopes` | `envelopes:write`                                                   |
 * | `createTemplates` | `templates:write`                                                   |
 * | `manageContracts` | `contracts:write`                                                   |
 * | `update`          | `webhooks:manage` (a workspace setting, like branding and agents)   |
 *
 * so an auditor's agent can read and never write, a sender's can do everything but webhooks,
 * and an owner's or administrator's can do everything an OAuth token can carry. No permission
 * allows `compat:firma-v1`: the compatibility facade is for service credentials only.
 */
final class AgentScopeCeiling
{
    /**
     * @var array<string, list<Scope>>
     */
    private const array PERMISSION_SCOPES = [
        'view' => [Scope::McpUse, Scope::EnvelopesRead, Scope::TemplatesRead, Scope::ContractsRead],
        'createEnvelopes' => [Scope::EnvelopesWrite],
        'createTemplates' => [Scope::TemplatesWrite],
        'manageContracts' => [Scope::ContractsWrite],
        'update' => [Scope::WebhooksManage],
    ];

    /**
     * Scopes one permission allows; none for a permission no agent scope corresponds to.
     *
     * @return list<Scope>
     */
    public static function forPermission(WorkspacePermission $permission): array
    {
        return self::PERMISSION_SCOPES[$permission->value] ?? [];
    }

    /**
     * Every scope this role allows, in the enum's canonical order.
     *
     * @return list<Scope>
     */
    public static function forRole(WorkspaceRole $role): array
    {
        $allowed = [];

        foreach ($role->permissions() as $permission) {
            foreach (self::forPermission($permission) as $scope) {
                $allowed[$scope->value] = true;
            }
        }

        return array_values(array_filter(
            Scope::cases(),
            static fn (Scope $scope): bool => isset($allowed[$scope->value]),
        ));
    }

    /**
     * What a token may do now: its scopes that the person's current role also allows. Unknown
     * scope strings are dropped rather than refused — a token cannot carry one Passport did
     * not know, and the catalog only ever narrows.
     *
     * @param  iterable<mixed>  $tokenScopes
     * @return list<Scope>
     */
    public static function effective(iterable $tokenScopes, WorkspaceRole $role): array
    {
        $granted = [];

        foreach ($tokenScopes as $value) {
            $scope = is_string($value) ? Scope::tryFrom($value) : null;

            if ($scope !== null) {
                $granted[$scope->value] = true;
            }
        }

        return array_values(array_filter(
            self::forRole($role),
            static fn (Scope $scope): bool => isset($granted[$scope->value]),
        ));
    }
}

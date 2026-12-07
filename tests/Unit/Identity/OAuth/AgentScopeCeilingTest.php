<?php

declare(strict_types=1);

namespace Tests\Unit\Identity\OAuth;

use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\OAuth\AgentScopeCeiling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one map from a person's role to what an agent acting for them may do (issue #242). Every
 * OAuth scope is covered by some role, the compatibility facade by none, and the map follows the
 * role's own permissions, so a change to either shows up here.
 */
final class AgentScopeCeilingTest extends TestCase
{
    /** @return array<string, array{WorkspaceRole, list<string>}> */
    public static function roles(): array
    {
        $all = ['envelopes:read', 'envelopes:write', 'templates:read', 'templates:write', 'contracts:read', 'contracts:write', 'webhooks:manage', 'mcp:use'];

        return [
            'owner' => [WorkspaceRole::Owner, $all],
            'admin' => [WorkspaceRole::Admin, $all],
            'sender' => [WorkspaceRole::Sender, ['envelopes:read', 'envelopes:write', 'templates:read', 'templates:write', 'contracts:read', 'contracts:write', 'mcp:use']],
            'auditor' => [WorkspaceRole::Auditor, ['envelopes:read', 'templates:read', 'contracts:read', 'mcp:use']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('roles')]
    public function test_each_role_allows_exactly_its_scopes(WorkspaceRole $role, array $expected): void
    {
        $allowed = array_map(static fn (Scope $scope): string => $scope->value, AgentScopeCeiling::forRole($role));

        sort($allowed);
        sort($expected);
        $this->assertSame($expected, $allowed);
    }

    public function test_the_effective_scopes_are_the_tokens_within_the_role(): void
    {
        $this->assertSame(
            [Scope::EnvelopesRead, Scope::McpUse],
            AgentScopeCeiling::effective(['mcp:use', 'envelopes:read', 'envelopes:write', 'webhooks:manage'], WorkspaceRole::Auditor),
        );
        $this->assertSame(
            [Scope::EnvelopesWrite],
            AgentScopeCeiling::effective(['envelopes:write', 'compat:firma-v1', 'not-a-scope'], WorkspaceRole::Sender),
        );
    }

    public function test_no_role_reaches_the_compatibility_facade_and_every_oauth_scope_is_reachable(): void
    {
        $reachable = [];

        foreach (WorkspaceRole::cases() as $role) {
            $this->assertNotContains(Scope::CompatFirmaV1, AgentScopeCeiling::forRole($role));

            foreach (AgentScopeCeiling::forRole($role) as $scope) {
                $reachable[$scope->value] = true;
            }
        }

        ksort($reachable);
        $catalog = array_keys(Scope::oauthCatalog());
        sort($catalog);
        $this->assertSame($catalog, array_keys($reachable));
    }
}

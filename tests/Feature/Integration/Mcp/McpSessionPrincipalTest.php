<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Mcp;

use App\Domain\Identity\Credentials\CurrentPrincipal;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\OAuth\AgentGrant;
use App\Domain\Integration\Mcp\McpSessionPrincipal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * The SDK's session principal comes from the credential that authenticated, so it is the same
 * whichever Authorization form carried that credential, and different for any other credential.
 */
class McpSessionPrincipalTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_service_credential_has_one_namespace_and_another_credential_another(): void
    {
        $scenario = NativeApiScenario::create();
        $first = $scenario->credential([Scope::McpUse]);
        $second = $scenario->credential([Scope::McpUse]);

        $principal = new CurrentPrincipal;
        $principal->bind($first->credential);
        $namespace = McpSessionPrincipal::of($principal);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $namespace);
        $this->assertStringNotContainsString($first->secret, $namespace);
        $this->assertNotSame(hash('sha256', $first->secret), $namespace);

        $again = new CurrentPrincipal;
        $again->bind($first->credential->fresh());
        $this->assertSame($namespace, McpSessionPrincipal::of($again));

        $other = new CurrentPrincipal;
        $other->bind($second->credential);
        $this->assertNotSame($namespace, McpSessionPrincipal::of($other));
    }

    public function test_an_agent_grant_is_namespaced_by_its_access_token(): void
    {
        $scenario = NativeApiScenario::create();
        $person = User::factory()->create();

        $grant = static fn (string $tokenId): AgentGrant => new AgentGrant(
            $person, $scenario->workspace, WorkspaceRole::Sender, 'client-1', 'Client', $tokenId, 'mcp', [Scope::McpUse], false,
        );

        $principal = new CurrentPrincipal;
        $principal->bindAgentGrant($grant('token-a'));
        $other = new CurrentPrincipal;
        $other->bindAgentGrant($grant('token-b'));

        $this->assertNotSame(McpSessionPrincipal::of($principal), McpSessionPrincipal::of($other));
    }

    public function test_an_unauthenticated_request_has_no_namespace(): void
    {
        $this->expectException(LogicException::class);

        McpSessionPrincipal::of(new CurrentPrincipal);
    }
}

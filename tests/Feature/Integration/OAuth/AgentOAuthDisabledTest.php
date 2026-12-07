<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\OAuth;

use App\Domain\Identity\Credentials\Scope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * With OAUTH_SERVER_ENABLED unset (the default), nothing of the agent OAuth server answers and
 * the API behaves exactly as it did before it existed: service credentials only, and no
 * challenge pointing anywhere.
 */
final class AgentOAuthDisabledTest extends TestCase
{
    use InteractsWithMcp;
    use RefreshDatabase;

    public function test_the_server_is_off_by_default_and_the_api_takes_service_credentials_only(): void
    {
        $this->assertFalse((bool) config('bherila-auth.oauth_server.enabled'));

        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->getJson('/.well-known/oauth-protected-resource/api/v1/mcp')->assertNotFound();
        $this->postJson('/oauth/register', [
            'client_name' => 'Synthetic agent',
            'redirect_uris' => ['http://127.0.0.1:3210/callback'],
        ])->assertNotFound();

        // Something shaped like an access token is just an unknown credential.
        $refused = $this->getJson('/api/v1/me', ['Authorization' => 'Bearer eyJhbGciOiJSUzI1NiJ9.e30.c2lnbmF0dXJl'])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_credential');
        $this->assertSame('Bearer realm="esign", error="invalid_token"', $refused->headers->get('WWW-Authenticate'));

        $issued = NativeApiScenario::create()->credential([Scope::McpUse, Scope::EnvelopesRead]);
        $this->getJson('/api/v1/me', NativeApiScenario::headers($issued))->assertOk();
        $this->mcpInitialize($issued)->assertOk();
    }
}

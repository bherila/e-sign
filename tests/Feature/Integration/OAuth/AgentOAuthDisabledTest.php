<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\OAuth;

use App\Domain\Identity\Credentials\Scope;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * The agent OAuth server is on wherever its signing keys are configured, and there is no other
 * switch. Without them (the default) nothing of it answers and the API behaves exactly as it did
 * before it existed: service credentials only, and no challenge pointing anywhere.
 */
final class AgentOAuthDisabledTest extends TestCase
{
    use InteractsWithMcp;
    use RefreshDatabase;

    protected function setUp(): void
    {
        if (self::keyFilesExist()) {
            $this->markTestSkipped('This checkout has storage/oauth-*.key files, which turn the server on.');
        }

        parent::setUp();
    }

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

    public function test_it_is_on_when_both_keys_are_configured_in_the_environment_or_as_files(): void
    {
        $this->assertFalse(self::enabled());

        // One half is not a configured pair.
        $this->withEnv(['PASSPORT_PRIVATE_KEY' => 'private'], fn () => $this->assertFalse(self::enabled()));
        $this->withEnv(['PASSPORT_PRIVATE_KEY' => 'private', 'PASSPORT_PUBLIC_KEY' => 'public'], fn () => $this->assertTrue(self::enabled()));

        // A storage directory of its own, so no other test process ever sees these files.
        $storage = sys_get_temp_dir().'/esign-oauth-keys-'.bin2hex(random_bytes(6));
        mkdir($storage);
        $real = $this->app->storagePath();
        $this->app->useStoragePath($storage);

        try {
            file_put_contents($storage.'/oauth-private.key', 'private');
            $this->assertFalse(self::enabled());
            file_put_contents($storage.'/oauth-public.key', 'public');
            $this->assertTrue(self::enabled());
        } finally {
            $this->app->useStoragePath($real);
            array_map(unlink(...), glob($storage.'/*') ?: []);
            rmdir($storage);
        }
    }

    /** What config/bherila-auth.php decides, read afresh, as `config:cache` would read it. */
    private static function enabled(): bool
    {
        return (bool) (require config_path('bherila-auth.php'))['oauth_server']['enabled'];
    }

    private static function keyFilesExist(): bool
    {
        $storage = dirname(__DIR__, 4).'/storage';

        return is_file($storage.'/oauth-private.key') || is_file($storage.'/oauth-public.key');
    }

    /** @param  array<string, string>  $env */
    private function withEnv(array $env, Closure $assert): void
    {
        foreach ($env as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        try {
            $assert();
        } finally {
            foreach (array_keys($env) as $key) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            }
        }
    }
}

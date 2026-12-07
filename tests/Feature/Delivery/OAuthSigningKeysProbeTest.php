<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery;

use App\Domain\Delivery\Health\HealthStatus;
use App\Domain\Delivery\Health\ProbeResult;
use App\Domain\Delivery\Health\Probes\OAuthSigningKeysProbe;
use App\Domain\Delivery\Health\ReadinessChecker;
use Laravel\Passport\Passport;
use RuntimeException;
use Tests\TestCase;

/**
 * The agent OAuth key pair as /health/ready and esign:doctor see it: off is fine, and on means a
 * pair Passport can load whose halves sign and verify together. No message ever carries key
 * material.
 */
final class OAuthSigningKeysProbeTest extends TestCase
{
    private string $keyPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keyPath = sys_get_temp_dir().'/esign-oauth-probe-'.bin2hex(random_bytes(6));
        mkdir($this->keyPath);
        Passport::loadKeysFrom($this->keyPath);
        config(['passport.private_key' => null, 'passport.public_key' => null]);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->keyPath.'/*') ?: []);
        rmdir($this->keyPath);
        Passport::$keyPath = null;

        parent::tearDown();
    }

    public function test_off_is_fine(): void
    {
        config(['bherila-auth.oauth_server.enabled' => false]);

        $result = $this->probe();

        $this->assertSame(HealthStatus::Ok, $result->status);
        $this->assertStringContainsString('off', $result->message);
    }

    public function test_a_matching_pair_in_the_environment_passes_without_printing_it(): void
    {
        [$private, $public] = self::pair();
        config([
            'bherila-auth.oauth_server.enabled' => true,
            // As a deployment writes them: one line each, newlines as `\n`.
            'passport.private_key' => str_replace("\n", '\n', $private),
            'passport.public_key' => str_replace("\n", '\n', $public),
        ]);

        $result = $this->probe();

        $this->assertSame(HealthStatus::Ok, $result->status, $result->message);
        $this->assertStringContainsString('PASSPORT_PRIVATE_KEY', $result->message);
        $this->assertStringNotContainsString('BEGIN', $result->message);
    }

    public function test_a_matching_pair_in_storage_passes(): void
    {
        [$private, $public] = self::pair();
        $this->writeKey('oauth-private.key', $private);
        $this->writeKey('oauth-public.key', $public);
        config(['bherila-auth.oauth_server.enabled' => true]);

        $result = $this->probe();

        $this->assertSame(HealthStatus::Ok, $result->status, $result->message);
        $this->assertStringContainsString('storage/oauth-private.key', $result->message);

        // Passport refuses a key file others can read, so the probe does too.
        chmod($this->keyPath.'/oauth-private.key', 0644);
        $result = $this->probe();

        $this->assertSame(HealthStatus::Fail, $result->status);
        $this->assertStringNotContainsString($this->keyPath, $result->message);
    }

    public function test_a_variable_holding_a_file_path_is_read_as_passport_reads_it(): void
    {
        [$private, $public] = self::pair();
        $this->writeKey('elsewhere-private.key', $private);
        $this->writeKey('elsewhere-public.key', $public);
        config([
            'bherila-auth.oauth_server.enabled' => true,
            'passport.private_key' => $this->keyPath.'/elsewhere-private.key',
            'passport.public_key' => 'file://'.$this->keyPath.'/elsewhere-public.key',
        ]);

        $result = $this->probe();

        $this->assertSame(HealthStatus::Ok, $result->status, $result->message);
        $this->assertStringNotContainsString($this->keyPath, $result->message);
    }

    public function test_a_key_shorter_than_the_token_signer_accepts_fails(): void
    {
        [$private, $public] = self::pair(1024);
        config([
            'bherila-auth.oauth_server.enabled' => true,
            'passport.private_key' => $private,
            'passport.public_key' => $public,
        ]);

        $result = $this->probe();

        $this->assertSame(HealthStatus::Fail, $result->status);
        $this->assertStringContainsString('RSA-1024', $result->message);
    }

    public function test_halves_of_two_different_pairs_fail(): void
    {
        [$private] = self::pair();
        [, $otherPublic] = self::pair();
        config([
            'bherila-auth.oauth_server.enabled' => true,
            'passport.private_key' => $private,
            'passport.public_key' => $otherPublic,
        ]);

        $result = $this->probe();

        $this->assertSame(HealthStatus::Fail, $result->status);
        $this->assertStringContainsString('does not belong', $result->message);
        $this->assertStringNotContainsString('BEGIN', $result->message);
    }

    public function test_an_unreadable_or_garbled_key_fails(): void
    {
        [, $public] = self::pair();
        config(['bherila-auth.oauth_server.enabled' => true, 'passport.public_key' => $public]);

        // Neither a variable nor a file for the private half.
        $this->assertSame(HealthStatus::Fail, $this->probe()->status);

        config(['passport.private_key' => 'not a key']);
        $result = $this->probe();

        $this->assertSame(HealthStatus::Fail, $result->status);
        $this->assertStringContainsString('could not be loaded', $result->message);
        $this->assertStringNotContainsString('not a key', $result->message);

        // A public key where the private one belongs loads, but cannot sign.
        config(['passport.private_key' => $public]);
        $result = $this->probe();

        $this->assertSame(HealthStatus::Fail, $result->status);
        $this->assertStringContainsString('not a usable private key', $result->message);
    }

    public function test_it_is_part_of_readiness(): void
    {
        config(['bherila-auth.oauth_server.enabled' => false]);

        $names = array_map(
            static fn (ProbeResult $result): string => $result->name,
            $this->app->make(ReadinessChecker::class)->run()->probes,
        );

        $this->assertContains('oauth_signing_keys', $names);
    }

    private function probe(): ProbeResult
    {
        return $this->app->make(OAuthSigningKeysProbe::class)->check();
    }

    private function writeKey(string $name, string $contents): void
    {
        file_put_contents($this->keyPath.'/'.$name, $contents);
        chmod($this->keyPath.'/'.$name, 0600);
    }

    /** @return array{0: string, 1: string} */
    private static function pair(int $bits = 2048): array
    {
        $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        if ($key === false || ! openssl_pkey_export($key, $private)) {
            throw new RuntimeException('Could not generate a test RSA key.');
        }

        return [(string) $private, (string) (openssl_pkey_get_details($key)['key'] ?? '')];
    }
}

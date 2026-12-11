<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\OAuth;

use DateTimeInterface;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The agent OAuth signing pair reaches the Docker web role alone (docker-compose.prod.example.yml,
 * issue #37), so the scheduler and the worker run with the OAuth server off in their own
 * configuration. That is only safe while the server's database bookkeeping does not depend on it:
 * the daily prunes the scheduler runs must still remove revoked, expired and unused rows that the
 * web role wrote, without either key. This boots as those roles do, with no key configured, over
 * rows shaped as the web role issues them.
 */
final class OAuthBookkeepingWithoutKeysTest extends TestCase
{
    use RefreshDatabase;

    private const BOOKKEEPING = ['passport:purge', 'bherila-auth:prune-dynamic-clients', 'bherila-auth:prune-refresh-token-families'];

    protected function setUp(): void
    {
        $storage = dirname(__DIR__, 4).'/storage';

        if (is_file($storage.'/oauth-private.key') || is_file($storage.'/oauth-public.key')) {
            $this->markTestSkipped('This checkout has storage/oauth-*.key files, which turn the server on.');
        }

        parent::setUp();
    }

    public function test_the_scheduled_oauth_bookkeeping_does_its_work_in_a_role_without_the_signing_keys(): void
    {
        // The worker's and the scheduler's configuration: no pair, so the server is off there.
        $this->assertFalse((bool) config('bherila-auth.oauth_server.enabled'));
        $this->assertEmpty(config('passport.private_key'));
        $this->assertEmpty(config('passport.public_key'));

        // And the schedule those roles run still holds every bookkeeping command.
        $scheduled = array_map(static fn (Event $event): string => (string) $event->command, app(Schedule::class)->events());

        foreach (self::BOOKKEEPING as $command) {
            $this->assertNotEmpty(array_filter($scheduled, static fn (string $line): bool => str_contains($line, $command)), "{$command} is not scheduled.");
        }

        $inUse = $this->client(registeredDaysAgo: 2);
        $stale = $this->client(registeredDaysAgo: 90);

        $this->accessToken('live', $inUse, expires: now()->addMinutes(15));
        $this->accessToken('revoked', $inUse, expires: now()->addMinutes(15), revoked: true);
        $this->accessToken('expired', $inUse, expires: now()->subDays(8));
        $this->refreshToken('live-refresh', 'live', expires: now()->addDays(30));
        $this->refreshToken('revoked-refresh', 'revoked', expires: now()->addDays(30), revoked: true);
        DB::table('oauth_auth_codes')->insert([
            ['id' => 'revoked-code', 'user_id' => 1, 'client_id' => $inUse, 'scopes' => '[]', 'revoked' => true, 'expires_at' => now()->addMinutes(5)],
        ]);

        $family = (string) Str::uuid();
        DB::table('oauth_refresh_token_families')->insert(['id' => $family, 'client_id' => $inUse, 'user_id' => '1', 'created_at' => now()->subDays(40), 'expires_at' => now()->subDays(2)]);
        DB::table('oauth_refresh_token_family_members')->insert([
            'kind' => 'refresh', 'token_id' => 'long-gone', 'family_id' => $family, 'expires_at' => now()->subDays(2),
        ]);

        foreach (self::BOOKKEEPING as $command) {
            $this->artisan($command)->assertSuccessful();
        }

        $this->assertSame(['live'], DB::table('oauth_access_tokens')->pluck('id')->all());
        $this->assertSame(['live-refresh'], DB::table('oauth_refresh_tokens')->pluck('id')->all());
        $this->assertSame(0, DB::table('oauth_auth_codes')->count());
        $this->assertSame([$inUse], DB::table('oauth_clients')->pluck('id')->all(), 'The unused self-registered client was not pruned.');
        $this->assertNotContains($stale, DB::table('oauth_clients')->pluck('id')->all());
        $this->assertSame(0, DB::table('oauth_refresh_token_family_members')->count());
        $this->assertSame(0, DB::table('oauth_refresh_token_families')->count());
    }

    /** A public client registered the way the web role registers one (RFC 7591). */
    private function client(int $registeredDaysAgo): string
    {
        $id = (string) Str::uuid();

        DB::table('oauth_clients')->insert([
            'id' => $id,
            'name' => 'Synthetic agent',
            'redirect_uris' => '["http://127.0.0.1:3210/callback"]',
            'grant_types' => '["authorization_code","refresh_token"]',
            'revoked' => false,
            'created_at' => now()->subDays($registeredDaysAgo),
            'updated_at' => now()->subDays($registeredDaysAgo),
            'dynamically_registered_at' => now()->subDays($registeredDaysAgo),
        ]);

        return $id;
    }

    private function accessToken(string $id, string $client, DateTimeInterface $expires, bool $revoked = false): void
    {
        DB::table('oauth_access_tokens')->insert([
            'id' => $id, 'user_id' => 1, 'client_id' => $client, 'scopes' => '[]', 'revoked' => $revoked,
            'created_at' => now()->subDays(9), 'updated_at' => now()->subDays(9), 'expires_at' => $expires,
        ]);
    }

    private function refreshToken(string $id, string $accessToken, DateTimeInterface $expires, bool $revoked = false): void
    {
        DB::table('oauth_refresh_tokens')->insert([
            'id' => $id, 'access_token_id' => $accessToken, 'revoked' => $revoked, 'expires_at' => $expires,
        ]);
    }
}

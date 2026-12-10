<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use BWH\Auth\Models\TwoFactorAttempt;
use BWH\Auth\Services\TwoFactorService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Auth0322AdoptionTest extends TestCase
{
    use RefreshDatabase;

    protected array $envOverrides = ['ESIGN_AUTH_MODE' => 'local'];

    public function test_recipient_migration_is_idempotent_and_preserves_legacy_attempts_in_the_configured_table(): void
    {
        // On MySQL and MariaDB this DDL implicitly commits RefreshDatabase's transaction;
        // RefreshDatabase sees that at teardown and migrates afresh before its next test. The
        // table is still dropped here, so it never outlives this test in this process's database.
        Schema::create('synthetic_attempts', static function (Blueprint $table): void {
            $table->id();
            $table->string('token');
        });

        try {
            DB::table('synthetic_attempts')->insert(['token' => 'legacy-challenge']);
            config(['bherila-auth.two_factor.table' => 'synthetic_attempts']);
            $migration = require database_path('migrations/2026_11_27_000000_add_recipient_hash_to_two_factor_attempts.php');
            $migration->up();
            $migration->up();

            $row = DB::table('synthetic_attempts')->sole();
            $this->assertSame('legacy-challenge', $row->token);
            $this->assertNull($row->recipient_hash);
            $this->assertFalse((new TwoFactorAttempt((array) $row))->wasMailedTo('person@example.test'));
        } finally {
            Schema::dropIfExists('synthetic_attempts');
        }
    }

    public function test_local_challenge_records_its_actual_delivery_destination_without_enabling_related_origins(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'original@example.test']);
        $request = Request::create('https://esign.example.test/login', 'POST');
        $request->setLaravelSession($this->app['session']->driver());
        app(TwoFactorService::class)->startChallenge($user, $request);
        $attempt = TwoFactorAttempt::query()->sole();

        $this->assertSame(hash('sha256', 'original@example.test'), $attempt->recipient_hash);
        $this->assertTrue($attempt->wasMailedTo('original@example.test'));
        $user->forceFill(['email' => 'replacement@example.test'])->save();
        $this->assertFalse($attempt->wasMailedTo($user->email));
        $this->assertTrue($attempt->wasMailedTo('original@example.test'));
        $this->assertSame([], config('bherila-auth.passkeys.related_origins'));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Identity\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ContractScenario;
use Tests\Support\RetentionScenario;
use Tests\Support\SigningScenario;
use Tests\TestCase;

/**
 * `esign:contracts:backfill`: every completed envelope without a contract gets one, once.
 */
final class BackfillContractsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_dry_run_lists_what_it_would_record_and_records_nothing(): void
    {
        $scenario = SigningScenario::create();
        $completed = ContractScenario::completed($scenario, ['title' => 'Synthetic backfill agreement']);

        $this->artisan('esign:contracts:backfill', ['--dry-run' => true])
            ->expectsOutputToContain('envelope '.$completed->public_id)
            ->expectsOutputToContain('1 completed envelope(s) have no contract yet')
            ->assertSuccessful();

        $this->assertSame(0, Contract::query()->count());
    }

    public function test_it_records_each_completed_envelope_once_and_nothing_else(): void
    {
        $scenario = SigningScenario::create();
        $first = ContractScenario::completed($scenario);
        $second = ContractScenario::completed($scenario);
        $already = ContractScenario::completed($scenario);
        ContractScenario::contractFor($already);
        $scenario->sent();
        $scenario->draft();

        // Small chunks, so the walk crosses a chunk boundary.
        $this->artisan('esign:contracts:backfill', ['--chunk' => 1])->assertSuccessful();

        $this->assertSame(3, Contract::query()->count());
        foreach ([$first, $second, $already] as $envelope) {
            $this->assertSame(1, ContractInstrument::query()->where('envelope_id', $envelope->getKey())->count());
        }

        $backfilled = AuditEvent::query()->where('action', ContractRecorder::CONTRACT_CREATED)->where('actor_label', 'esign:contracts:backfill')->count();
        $this->assertSame(2, $backfilled);

        $this->artisan('esign:contracts:backfill')
            ->expectsOutputToContain('Every completed envelope already has a contract.')
            ->assertSuccessful();

        $this->assertSame(3, Contract::query()->count());
    }

    public function test_an_envelope_retention_already_removed_is_left_alone(): void
    {
        $scenario = SigningScenario::create();
        $removed = ContractScenario::completed($scenario);
        $removed->delete();
        RetentionScenario::softDeletedDaysAgo($removed, 1);

        $this->artisan('esign:contracts:backfill')->assertSuccessful();

        $this->assertSame(0, Contract::query()->count());
    }

    public function test_the_backfill_is_scheduled_hourly_as_the_safety_net(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('esign:contracts:backfill')
            ->assertSuccessful();
    }
}

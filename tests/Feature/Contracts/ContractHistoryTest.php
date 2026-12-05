<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\ContractLegalHold;
use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ContractScenario;
use Tests\Support\DocumentWorkspace;
use Tests\Support\ImportScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * A contract's history (docs/contracts/README.md, "History"): every change, oldest first, paged
 * by cursor, read from the audit trail without a query per entry. A moved document's arrival
 * stays in the history it happened in; each side shows the move.
 */
final class ContractHistoryTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        config(['esign.contracts.timezone' => 'UTC', 'esign.contracts.expiring_lead_days' => 30]);
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
    }

    public function test_every_change_is_listed_oldest_first_across_pages(): void
    {
        $contract = $this->contract('HI-1');
        $this->tick();
        $this->postJson('/api/v1/contracts/'.$contract->public_id.'/instruments/'.$contract->instruments()->sole()->public_id.'/terms', [
            'terms' => ['effective_date' => '2025-02-01', 'notice_period_days' => 30],
            'note' => 'Synthetic terms',
        ], $this->write())->assertOk();
        $this->tick();
        $envelope = ContractScenario::completedAgainst($this->scenario->signing, ['id' => $contract->public_id, 'kind' => 'amendment'], [
            'title' => 'Synthetic amendment one',
        ]);
        $this->tick();
        app(ContractRecorder::class)->recordCompletedEnvelope($envelope, AuditActor::system('tests'));
        $this->tick();
        $this->postJson('/api/v1/contracts/'.$contract->public_id.'/notices', [
            'kind' => 'termination',
            'effective_date' => '2026-06-30',
            'reason' => 'Synthetic termination letter',
        ], $this->write())->assertCreated();
        $this->tick();
        app(ContractLegalHold::class)->place($contract->refresh(), 'Synthetic hold', AuditActor::system('tests'));
        $this->tick();
        app(ContractLegalHold::class)->release($contract->refresh(), 'Synthetic release', AuditActor::system('tests'));

        $entries = [];
        $cursor = null;
        $pages = 0;

        do {
            $response = $this->getJson($this->url($contract).'?limit=3'.($cursor === null ? '' : '&cursor='.$cursor), $this->read())->assertOk();
            $this->assertLessThanOrEqual(3, count((array) $response->json('data')));
            $entries = [...$entries, ...(array) $response->json('data')];
            $cursor = $response->json('meta.next_cursor');
            $pages++;
        } while ($cursor !== null && $pages < 20);

        $this->assertGreaterThan(2, $pages);
        $types = array_column($entries, 'type');

        $this->assertSame([
            'contract_created',
            'instrument_imported',
            'terms_changed',
            'envelope_linked',
            'instrument_attached',
            'notice_recorded',
            'terms_changed',
            'status_changed',
            'legal_hold_placed',
            'legal_hold_released',
        ], $types);

        $times = array_column($entries, 'at');
        $sorted = $times;
        sort($sorted);
        $this->assertSame($sorted, $times);

        $this->assertSame('Amendment (#2) signed here (“Synthetic amendment one”).', $entries[4]['summary']);
        $this->assertSame($envelope->public_id, $entries[4]['details']['envelope_id']);
        $this->assertSame('Synthetic termination letter', $entries[5]['details']['reason']);
        $this->assertSame('2026-06-30', $entries[6]['details']['changes']['termination_effective_date']['to']);
        $this->assertSame('active', $entries[7]['details']['from']);
        $this->assertSame('expiring', $entries[7]['details']['to']);
        $this->assertSame('Synthetic hold', $entries[8]['details']['reason']);
        $this->assertSame('system', $entries[8]['actor']['type']);
    }

    public function test_a_move_shows_on_both_sides_and_the_arrival_stays_where_it_happened(): void
    {
        $from = $this->contract('HM-A');
        $to = $this->contract('HM-B', ['contract_reference' => 'SYN-HM-B']);
        $amendment = (string) $this->postJson('/api/v1/contracts/import', ImportScenario::body('HM-A-1', [
            'kind' => 'amendment',
            'contract_id' => $from->public_id,
            'executed_date' => '2025-06-01',
            'effective_date' => '2025-06-01',
            'title' => null,
        ]), $this->write())->assertCreated()->json('instrument.id');

        $this->postJson('/api/v1/contracts/'.$from->public_id.'/instruments/'.$amendment.'/move', [
            'to_contract_reference' => 'SYN-HM-B',
            'reason' => 'Synthetic: wrong contract',
        ], $this->write())->assertOk();

        $source = (array) $this->getJson($this->url($from), $this->read())->assertOk()->json('data');
        $target = (array) $this->getJson($this->url($to), $this->read())->assertOk()->json('data');

        $this->assertSame(['contract_created', 'instrument_imported', 'instrument_imported', 'instrument_moved_out'], array_column($source, 'type'));
        $this->assertSame($amendment, $source[2]['details']['instrument_id']);
        $this->assertSame('Synthetic: wrong contract', $source[3]['details']['reason']);
        $this->assertSame($to->public_id, $source[3]['details']['to_contract_id']);

        $this->assertSame(['contract_created', 'instrument_imported', 'instrument_moved_in'], array_column($target, 'type'));
        $this->assertSame($from->public_id, $target[2]['details']['from_contract_id']);
        $this->assertSame(2, $target[2]['details']['to_sequence']);
    }

    public function test_a_page_costs_the_same_number_of_queries_however_long_it_is(): void
    {
        $contract = $this->contract('HQ-1');

        foreach (range(1, 6) as $index) {
            $this->postJson('/api/v1/contracts/'.$contract->public_id.'/notices', [
                'kind' => 'notice',
                'effective_date' => '2026-07-0'.$index,
                'reason' => 'Synthetic notice '.$index,
            ], $this->write())->assertCreated();
        }

        $short = $this->queriesFor($this->url($contract).'?limit=2');
        $long = $this->queriesFor($this->url($contract).'?limit=50');

        $this->assertSame($short, $long);
    }

    public function test_every_member_reads_it_and_nobody_else_does(): void
    {
        $contract = $this->contract('HR-1');
        $workspace = $this->scenario->workspace;
        $page = '/workspaces/'.$workspace->public_id.'/contracts/'.$contract->public_id.'/history';

        $this->actingAs(DocumentWorkspace::memberOf($workspace, WorkspaceRole::Auditor))
            ->getJson($page.'?limit=1')
            ->assertOk()
            ->assertJsonPath('data.0.type', 'contract_created')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.next_cursor', fn (mixed $cursor): bool => is_string($cursor) && $cursor !== '');

        $this->actingAs(User::factory()->create())->getJson($page)->assertNotFound();

        $other = NativeApiScenario::create();
        $this->getJson($this->url($contract), NativeApiScenario::headers($other->credential([Scope::ContractsRead])))->assertNotFound();
        $this->getJson($this->url($contract), $this->write())->assertForbidden();
        $this->getJson($this->url($contract).'?cursor=not-a-cursor', $this->read())->assertUnprocessable();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function contract(string $sourceId, array $overrides = []): Contract
    {
        $id = (string) $this->postJson('/api/v1/contracts/import', ImportScenario::body($sourceId, $overrides), $this->write())
            ->assertCreated()
            ->json('contract.id');

        return Contract::query()->where('public_id', $id)->sole();
    }

    private function queriesFor(string $url): int
    {
        $headers = $this->read();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url, $headers)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    /** A second later, so entries written by separate calls are told apart by time as well as order. */
    private function tick(): void
    {
        $this->travel(1)->seconds();
    }

    private function url(Contract $contract): string
    {
        return '/api/v1/contracts/'.$contract->public_id.'/history';
    }

    /**
     * @return array<string, string>
     */
    private function read(): array
    {
        return NativeApiScenario::headers($this->scenario->credential([Scope::ContractsRead]));
    }

    /**
     * @return array<string, string>
     */
    private function write(): array
    {
        return NativeApiScenario::headers($this->scenario->credential([Scope::ContractsWrite]));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Identity\Credentials\Scope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ContractScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * `GET /api/v1/contracts` and `GET /api/v1/contracts/{contract}`.
 *
 * Pinned: tenancy (another workspace's contracts are never listed and are a 404 by id), the
 * scope, newest first with a cursor that neither skips nor repeats, the three filters, and the
 * instruments on the detail.
 */
final class ContractApiTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scenario = NativeApiScenario::create();
    }

    public function test_the_list_is_this_workspaces_contracts_newest_first_and_no_others(): void
    {
        $first = $this->contract(['title' => 'First synthetic contract']);
        $second = $this->contract(['title' => 'Second synthetic contract']);

        $other = NativeApiScenario::create();
        ContractScenario::contractFor(ContractScenario::completed($other->signing, ['title' => 'Another tenant']));

        $this->getJson('/api/v1/contracts', $this->headers())
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second->public_id)
            ->assertJsonPath('data.0.title', 'Second synthetic contract')
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.counterparties.0.email', 'signer@example.test')
            ->assertJsonPath('data.0.instrument_count', 1)
            ->assertJsonPath('data.0.legal_hold', false)
            ->assertJsonPath('data.1.id', $first->public_id)
            ->assertJsonMissingPath('data.0.instruments')
            ->assertJsonPath('meta.next_cursor', null);
    }

    public function test_the_cursor_walks_newest_first_without_skipping_or_repeating(): void
    {
        $ids = [];
        foreach (range(1, 5) as $n) {
            $ids[] = $this->contract(['title' => "Synthetic contract {$n}"])->public_id;
        }

        $seen = [];
        $cursor = null;

        do {
            $response = $this->getJson('/api/v1/contracts?limit=2'.($cursor ? '&cursor='.$cursor : ''), $this->headers())->assertOk();
            $seen = [...$seen, ...array_column((array) $response->json('data'), 'id')];
            $cursor = $response->json('meta.next_cursor');
        } while (is_string($cursor));

        $this->assertSame(array_reverse($ids), $seen);
    }

    public function test_the_status_filter_narrows_and_an_unknown_status_is_refused(): void
    {
        $this->contract();

        $this->getJson('/api/v1/contracts?status=active', $this->headers())->assertOk()->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/contracts?status=active,expired', $this->headers())->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/contracts?status=expired', $this->headers())->assertOk()->assertJsonCount(0, 'data');

        $this->getJson('/api/v1/contracts?status=active,lapsed', $this->headers())
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_the_reference_filter_is_an_exact_match(): void
    {
        $referenced = $this->contract();
        $this->contract();
        DB::table('contracts')->where('id', $referenced->getKey())->update(['reference' => 'SYN-001']);

        $this->getJson('/api/v1/contracts?reference=SYN-001', $this->headers())
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $referenced->public_id)
            ->assertJsonPath('data.0.reference', 'SYN-001');

        $this->getJson('/api/v1/contracts?reference=SYN', $this->headers())->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_counterparty_filter_is_a_case_insensitive_substring_whose_wildcards_are_literal(): void
    {
        $match = $this->contract();
        $other = $this->contract();
        $this->setCounterparties($match, [['name' => 'Zoë 100% Ltd', 'email' => 'legal@zoe.example.test']]);
        $this->setCounterparties($other, [['name' => 'Zoe 1000 Ltd', 'email' => 'legal@other.example.test']]);

        $this->getJson('/api/v1/contracts?counterparty='.urlencode('ZOË 100%'), $this->headers())
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $match->public_id);

        $this->getJson('/api/v1/contracts?counterparty='.urlencode('ZOE.EXAMPLE'), $this->headers())
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $match->public_id);

        $this->getJson('/api/v1/contracts?counterparty=nobody-matches', $this->headers())->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_detail_carries_the_instruments_in_order_with_their_source(): void
    {
        $envelope = ContractScenario::completed($this->scenario->signing, ['title' => 'Synthetic detail contract']);
        $contract = ContractScenario::contractFor($envelope);

        $this->getJson('/api/v1/contracts/'.$contract->public_id, $this->headers())
            ->assertOk()
            ->assertJsonPath('id', $contract->public_id)
            ->assertJsonPath('title', 'Synthetic detail contract')
            ->assertJsonPath('instrument_count', 1)
            ->assertJsonPath('instruments.0.sequence', 1)
            ->assertJsonPath('instruments.0.kind', 'original')
            ->assertJsonPath('instruments.0.restates', false)
            ->assertJsonPath('instruments.0.source', 'envelope')
            ->assertJsonPath('instruments.0.envelope_id', $envelope->public_id)
            ->assertJsonPath('instruments.0.executed_at', $envelope->completed_at?->toIso8601String())
            ->assertJsonPath('instruments.0.effective_at', null)
            ->assertJsonPath('instruments.0.attached_by.type', 'system');
    }

    public function test_another_tenants_contract_is_a_404_like_one_that_does_not_exist(): void
    {
        $other = NativeApiScenario::create();
        $theirs = ContractScenario::contractFor(ContractScenario::completed($other->signing));

        $this->getJson('/api/v1/contracts/'.$theirs->public_id, $this->headers())
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');

        $this->getJson('/api/v1/contracts/01JZZZZZZZZZZZZZZZZZZZZZZZ', $this->headers())
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
    }

    public function test_reading_contracts_needs_its_own_scope(): void
    {
        $contract = $this->contract();
        $envelopesOnly = NativeApiScenario::headers($this->scenario->credential([Scope::EnvelopesRead, Scope::EnvelopesWrite]));

        $this->getJson('/api/v1/contracts', $envelopesOnly)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');

        $this->getJson('/api/v1/contracts/'.$contract->public_id, $envelopesOnly)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function contract(array $overrides = []): Contract
    {
        return ContractScenario::contractFor(ContractScenario::completed($this->scenario->signing, $overrides));
    }

    /**
     * @param  list<array{name: string|null, email: string|null}>  $parties
     */
    private function setCounterparties(Contract $contract, array $parties): void
    {
        $contract->refresh();
        $contract->counterparties = $parties;
        $contract->save();
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return NativeApiScenario::headers($this->scenario->credential([Scope::ContractsRead]));
    }
}

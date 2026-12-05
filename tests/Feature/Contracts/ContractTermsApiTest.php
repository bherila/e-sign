<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ContractScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * `POST /api/v1/contracts/{contract}/instruments/{instrument}/terms`, and the terms, derived
 * dates and `expiring_before` filter on the read side.
 */
final class ContractTermsApiTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        config(['esign.contracts.timezone' => 'UTC', 'esign.contracts.expiring_lead_days' => 30]);
        $this->travelTo(CarbonImmutable::parse('2027-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
    }

    public function test_terms_are_recorded_and_the_contract_comes_back_as_they_leave_it(): void
    {
        $contract = $this->contract();
        $instrument = $contract->instruments()->firstOrFail();

        $this->postJson($this->termsUrl($contract, $instrument->public_id), [
            'terms' => [
                'effective_date' => '2027-01-01',
                'term_end' => '2027-07-10',
                'auto_renew' => false,
                'notice_period_days' => 30,
            ],
            'note' => 'Synthetic terms from the executed copy',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertOk()
            ->assertJsonPath('id', $contract->public_id)
            ->assertJsonPath('status', 'expiring')
            ->assertJsonPath('effective_date', '2027-01-01')
            ->assertJsonPath('current_term_end', '2027-07-10')
            ->assertJsonPath('ends_on', '2027-07-10')
            ->assertJsonPath('notice_deadline', null)
            ->assertJsonPath('terminates_on', null)
            ->assertJsonPath('ended_at', null)
            ->assertJsonPath('terms.term_end.value', '2027-07-10')
            ->assertJsonPath('terms.term_end.instrument_id', $instrument->public_id)
            ->assertJsonPath('terms.auto_renew.value', false)
            ->assertJsonPath('terms.renewal_term_months.value', null)
            ->assertJsonPath('instruments.0.terms.notice_period_days', 30)
            ->assertJsonCount(4, 'term_history')
            ->assertJsonPath('term_history.0.instrument_id', $instrument->public_id)
            ->assertJsonPath('term_history.0.instrument_kind', 'original')
            ->assertJsonPath('term_history.0.note', 'Synthetic terms from the executed copy')
            ->assertJsonPath('term_history.0.set_by.type', 'system');

        $audit = AuditEvent::query()->where('action', TermsRecorder::TERMS_SET)->sole();
        $this->assertStringStartsWith('integration.native credential ', (string) $audit->actor_label);
    }

    public function test_invalid_terms_are_a_422_naming_each_field_and_nothing_is_written(): void
    {
        $contract = $this->contract();
        $instrument = $contract->instruments()->firstOrFail();

        $this->postJson($this->termsUrl($contract, $instrument->public_id), [
            'terms' => ['term_end' => '31/12/2027', 'termination_effective_date' => '2027-12-31'],
            'note' => 'Synthetic',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['terms.term_end', 'terms.termination_effective_date']]]]);

        $this->postJson($this->termsUrl($contract, $instrument->public_id), [
            'terms' => ['term_end' => '2027-12-31'],
        ], $this->headers([Scope::ContractsWrite]))
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['note']]]]);

        $this->assertSame(0, AuditEvent::query()->where('action', TermsRecorder::TERMS_SET)->count());
    }

    public function test_writing_needs_contracts_write_and_reading_does_not_grant_it(): void
    {
        $contract = $this->contract();
        $instrument = $contract->instruments()->firstOrFail();
        $body = ['terms' => ['term_end' => '2027-12-31'], 'note' => 'Synthetic'];

        $this->postJson($this->termsUrl($contract, $instrument->public_id), $body, $this->headers([Scope::ContractsRead]))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope');

        $this->postJson($this->termsUrl($contract, $instrument->public_id), $body, $this->headers([Scope::ContractsWrite]))
            ->assertOk();
    }

    public function test_another_tenants_contract_or_another_contracts_instrument_is_a_404(): void
    {
        $mine = $this->contract();
        $otherOfMine = $this->contract();
        $theirs = ContractScenario::contractFor(ContractScenario::completed(NativeApiScenario::create()->signing));
        $body = ['terms' => ['term_end' => '2027-12-31'], 'note' => 'Synthetic'];
        $headers = $this->headers([Scope::ContractsWrite]);

        $this->postJson($this->termsUrl($theirs, $theirs->instruments()->firstOrFail()->public_id), $body, $headers)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');

        $this->postJson($this->termsUrl($mine, $otherOfMine->instruments()->firstOrFail()->public_id), $body, $headers)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');

        $this->assertSame(0, AuditEvent::query()->where('action', TermsRecorder::TERMS_SET)->count());
    }

    public function test_expiring_before_finds_what_ends_or_needs_notice_by_that_date(): void
    {
        $ending = $this->contract();
        $renewing = $this->contract();
        $later = $this->contract();
        $ended = $this->contract();
        $this->contract(); // No terms at all.

        $write = $this->headers([Scope::ContractsWrite]);
        $this->setTerms($ending, ['term_end' => '2027-07-31'], $write);
        $this->setTerms($renewing, ['term_end' => '2027-12-31', 'auto_renew' => true, 'renewal_term_months' => 12, 'notice_period_days' => 150], $write);
        $this->setTerms($later, ['term_end' => '2028-06-30'], $write);
        $this->setTerms($ended, ['term_end' => '2027-01-31'], $write);

        $read = $this->headers([Scope::ContractsRead]);

        // Renewing: notice deadline 2027-12-31 minus 150 days = 2027-08-03.
        $found = $this->getJson('/api/v1/contracts?expiring_before=2027-08-31', $read)->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$ending->public_id, $renewing->public_id], array_column((array) $found, 'id'));

        $found = $this->getJson('/api/v1/contracts?expiring_before=2027-07-31', $read)->assertOk()->json('data');
        $this->assertSame([$ending->public_id], array_column((array) $found, 'id'));

        $this->getJson('/api/v1/contracts?status=expired', $read)->assertOk()->assertJsonPath('data.0.id', $ended->public_id);

        $this->getJson('/api/v1/contracts?expiring_before=next-week', $read)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');
    }

    private function contract(): Contract
    {
        return ContractScenario::contractFor(ContractScenario::completed($this->scenario->signing));
    }

    /**
     * @param  array<string, mixed>  $terms
     * @param  array<string, string>  $headers
     */
    private function setTerms(Contract $contract, array $terms, array $headers): void
    {
        $this->postJson(
            $this->termsUrl($contract, $contract->instruments()->firstOrFail()->public_id),
            ['terms' => $terms, 'note' => 'Synthetic'],
            $headers,
        )->assertOk();
    }

    private function termsUrl(Contract $contract, string $instrumentId): string
    {
        return '/api/v1/contracts/'.$contract->public_id.'/instruments/'.$instrumentId.'/terms';
    }

    /**
     * @param  list<Scope>  $scopes
     * @return array<string, string>
     */
    private function headers(array $scopes): array
    {
        return NativeApiScenario::headers($this->scenario->credential($scopes));
    }
}

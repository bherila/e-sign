<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\Enums\ContractEvent;
use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\InstrumentSource;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractNotification;
use App\Domain\Contracts\Status\ContractStatusRefresher;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Delivery\Webhooks\Models\OutboxEvent;
use App\Domain\Identity\Audit\AuditActor;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ContractScenario;
use Tests\Support\ImportScenario;
use Tests\Support\SigningScenario;
use Tests\TestCase;

/**
 * `esign:contracts:refresh-status`: time moves a contract, the job notices, and each contract
 * webhook goes out exactly once per period however often the job runs.
 */
final class RefreshContractStatusCommandTest extends TestCase
{
    use RefreshDatabase;

    private Contract $contract;

    protected function setUp(): void
    {
        parent::setUp();

        config(['esign.contracts.timezone' => 'UTC', 'esign.contracts.expiring_lead_days' => 30]);
        $this->contract = ContractScenario::contractFor(ContractScenario::completed(SigningScenario::create()));
    }

    public function test_a_fixed_term_moves_from_active_to_expiring_to_expired_with_one_event_each(): void
    {
        $this->setTerms(['effective_date' => '2027-01-01', 'term_end' => '2027-12-31'], asOf: '2027-06-01');
        $this->assertSame(ContractStatus::Active, $this->contract->refresh()->status);
        $this->assertSame([], $this->events());

        $this->runOn('2027-12-05');
        $this->assertSame(ContractStatus::Expiring, $this->contract->refresh()->status);
        $this->runOn('2027-12-06');
        $this->assertSame([ContractEvent::Expiring->value], $this->events());

        $this->runOn('2028-01-01');
        $this->runOn('2028-01-01');
        $contract = $this->contract->refresh();
        $this->assertSame(ContractStatus::Expired, $contract->status);
        $this->assertSame('2027-12-31', $contract->ended_at?->toDateString());
        $this->assertSame([ContractEvent::Expiring->value, ContractEvent::Expired->value], $this->events());

        $expired = OutboxEvent::query()->where('event_name', ContractEvent::Expired->value)->sole();
        $this->assertSame($contract->public_id, $expired->payload['contract']['id']);
        $this->assertSame('expired', $expired->payload['contract']['status']);
        $this->assertSame('2027-12-31', $expired->payload['contract']['ended_on']);
        $this->assertSame('2027-12-31', $expired->payload['contract']['terms']['term_end']);
        $this->assertSame('2028-01-01', $expired->payload['as_of']);
        $this->assertArrayNotHasKey('counterparties', $expired->payload['contract']);
    }

    public function test_a_renewing_term_announces_its_notice_deadline_and_each_renewal_once(): void
    {
        $this->setTerms([
            'effective_date' => '2027-01-01',
            'term_end' => '2027-12-31',
            'auto_renew' => true,
            'renewal_term_months' => 12,
            'notice_period_days' => 60,
        ], asOf: '2027-06-01');

        // Notice deadline 2027-11-01; the window opens 2027-10-02.
        $this->runOn('2027-10-02');
        $this->runOn('2027-10-15');
        $this->assertSame(ContractStatus::Expiring, $this->contract->refresh()->status);
        $this->assertSame('2027-11-01', $this->contract->notice_deadline);
        $this->assertSame([ContractEvent::Expiring->value, ContractEvent::NoticeDeadline->value], $this->events());

        $this->runOn('2027-11-02');
        $this->assertSame(ContractStatus::Active, $this->contract->refresh()->status);

        $this->runOn('2028-01-01');
        $this->runOn('2028-01-02');
        $contract = $this->contract->refresh();
        $this->assertSame(ContractStatus::Active, $contract->status);
        $this->assertSame('2028-12-31', $contract->current_term_end);
        $this->assertNull($contract->ended_at);

        $renewed = OutboxEvent::query()->where('event_name', ContractEvent::Renewed->value)->sole();
        $this->assertSame('2027-12-31', $renewed->payload['previous_term_end']);
        $this->assertSame('2028-12-31', $renewed->payload['contract']['current_term_end']);

        // Next year's window is a new period.
        $this->runOn('2028-10-10');
        $this->assertSame(2, OutboxEvent::query()->where('event_name', ContractEvent::NoticeDeadline->value)->count());
        $this->assertSame(
            ['term_end:2027-12-31', 'term_end:2028-12-31'],
            ContractNotification::query()->where('event', ContractEvent::NoticeDeadline->value)->orderBy('id')->pluck('period')->all(),
        );
    }

    public function test_a_non_renewal_notice_stops_the_renewal_and_the_contract_expires(): void
    {
        $this->setTerms(['term_end' => '2027-12-31', 'auto_renew' => true, 'renewal_term_months' => 12], asOf: '2027-06-01');
        $this->instrument(InstrumentKind::NonRenewalNotice, effectiveAt: '2027-09-15');

        $this->runOn('2027-12-15');
        $this->assertSame(ContractStatus::Expiring, $this->contract->refresh()->status);

        $this->runOn('2028-01-01');
        $contract = $this->contract->refresh();
        $this->assertSame(ContractStatus::Expired, $contract->status);
        $this->assertSame('2027-12-31', $contract->ended_at?->toDateString());
        $this->assertSame(0, OutboxEvent::query()->where('event_name', ContractEvent::Renewed->value)->count());
        $this->assertSame(1, OutboxEvent::query()->where('event_name', ContractEvent::Expired->value)->count());
    }

    public function test_a_future_termination_reads_active_with_its_date_then_terminates(): void
    {
        $this->setTerms(['term_end' => '2029-12-31'], asOf: '2027-01-10');
        $termination = $this->instrument(InstrumentKind::Termination, effectiveAt: '2027-01-15');
        app(TermsRecorder::class)->set(
            $termination,
            ['termination_effective_date' => '2027-06-01'],
            'Synthetic termination for convenience',
            AuditActor::system('tests'),
            TermDate::parse('2027-01-20'),
        );

        $contract = $this->contract->refresh();
        $this->assertSame(ContractStatus::Active, $contract->status);
        $this->assertSame('2027-06-01', $contract->terminates_on);

        $this->runOn('2027-06-01');
        $contract = $this->contract->refresh();
        $this->assertSame(ContractStatus::Terminated, $contract->status);
        $this->assertSame('2027-06-01', $contract->ended_at?->toDateString());
        $this->assertSame([ContractEvent::Terminated->value], $this->events(), 'The job never ran inside the lead time, so there was no expiring event to send.');
    }

    public function test_a_contract_with_no_terms_stays_active_and_publishes_nothing(): void
    {
        $this->runOn('2030-01-01');

        $contract = $this->contract->refresh();
        $this->assertSame(ContractStatus::Active, $contract->status);
        $this->assertNull($contract->ended_at);
        $this->assertSame([], $this->events());
    }

    public function test_an_event_already_recorded_is_not_published_again_and_the_index_refuses_a_duplicate(): void
    {
        $this->setTerms(['term_end' => '2027-12-31'], asOf: '2027-06-01');

        // As if a concurrent run had already published it.
        ContractNotification::query()->create([
            'contract_id' => $this->contract->getKey(),
            'event' => ContractEvent::Expired->value,
            'period' => 'term_end:2027-12-31',
            'outbox_event_id' => null,
            'emitted_at' => CarbonImmutable::now(),
        ]);

        $outcome = app(ContractStatusRefresher::class)->refresh($this->contract, TermDate::parse('2028-02-01'));
        $this->assertSame([], $outcome->published);
        $this->assertSame(ContractStatus::Expired, $this->contract->refresh()->status);

        $this->expectException(UniqueConstraintViolationException::class);
        ContractNotification::query()->create([
            'contract_id' => $this->contract->getKey(),
            'event' => ContractEvent::Expired->value,
            'period' => 'term_end:2027-12-31',
            'emitted_at' => CarbonImmutable::now(),
        ]);
    }

    public function test_the_command_walks_every_contract_in_chunks(): void
    {
        $other = ContractScenario::contractFor(ContractScenario::completed(SigningScenario::create()));
        $this->setTerms(['term_end' => '2027-12-31'], asOf: '2027-06-01');
        app(TermsRecorder::class)->set($other->instruments()->firstOrFail(), ['term_end' => '2027-03-31'], 'Synthetic', AuditActor::system('tests'), TermDate::parse('2027-01-01'));

        $this->travelTo(CarbonImmutable::parse('2028-01-05 09:00:00', 'UTC'));
        $this->artisan('esign:contracts:refresh-status', ['--chunk' => 1])
            ->expectsOutputToContain('Refreshed 2 contract(s) as of 2028-01-05 (UTC)')
            ->assertSuccessful();

        $this->assertSame(ContractStatus::Expired, $this->contract->refresh()->status);
        $this->assertSame(ContractStatus::Expired, $other->refresh()->status);
    }

    public function test_today_is_read_in_the_configured_zone(): void
    {
        config(['esign.contracts.timezone' => 'Pacific/Auckland']);
        $this->setTerms(['term_end' => '2027-12-31'], asOf: '2027-06-01');

        // 11:30 UTC on 31 December is already 1 January in Auckland.
        $this->travelTo(CarbonImmutable::parse('2027-12-31 11:30:00', 'UTC'));
        $this->artisan('esign:contracts:refresh-status')->assertSuccessful();

        $this->assertSame(ContractStatus::Expired, $this->contract->refresh()->status);
    }

    /**
     * @param  array<string, mixed>  $terms
     */
    private function setTerms(array $terms, string $asOf): void
    {
        app(TermsRecorder::class)->set(
            $this->contract->instruments()->firstOrFail(),
            $terms,
            'Synthetic terms',
            AuditActor::system('tests'),
            TermDate::parse($asOf),
        );
    }

    private function instrument(InstrumentKind $kind, string $effectiveAt): ContractInstrument
    {
        $instrument = new ContractInstrument([
            'contract_id' => $this->contract->getKey(),
            'sequence' => (int) $this->contract->instruments()->max('sequence') + 1,
            'kind' => $kind,
            'restates' => false,
            'source' => InstrumentSource::Imported,
            'envelope_id' => null,
            'imported_record_id' => ImportScenario::record($this->contract->workspace_id, $kind->value.'-'.$effectiveAt)->getKey(),
            'executed_at' => CarbonImmutable::parse($effectiveAt.' 10:00:00', 'UTC'),
            'effective_at' => CarbonImmutable::parse($effectiveAt, 'UTC'),
            'attached_by_type' => 'system',
            'attached_by_id' => null,
            'attached_by_label' => 'tests',
            'attached_at' => CarbonImmutable::now(),
        ]);
        $instrument->save();

        return $instrument;
    }

    private function runOn(string $date): void
    {
        $this->travelTo(CarbonImmutable::parse($date.' 00:05:00', 'UTC'));
        $this->artisan('esign:contracts:refresh-status')->assertSuccessful();
    }

    /**
     * @return list<string>
     */
    private function events(): array
    {
        return OutboxEvent::query()
            ->where('event_name', 'like', 'esign.contract.%')
            ->orderBy('id')
            ->pluck('event_name')
            ->all();
    }
}

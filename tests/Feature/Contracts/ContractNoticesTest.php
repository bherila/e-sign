<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Enums\ContractFlag;
use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Enums\InstrumentSource;
use App\Domain\Contracts\Lifecycle\NoticeRecorder;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ImportedRecord;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DocumentWorkspace;
use Tests\Support\ImportScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * Recording a notice that was given but never signed here (docs/contracts/README.md, "Recorded
 * notices"): a termination, a non-renewal notice or any other notice, with the day it takes
 * effect, why it was given, and the letter when there is one. The date drives the contract's
 * terms and status like any other instrument's.
 */
final class ContractNoticesTest extends TestCase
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

    public function test_a_termination_notice_ends_the_contract_on_its_effective_date(): void
    {
        $contract = $this->importedContract('N-1');

        $response = $this->postJson($this->noticesUrl($contract), [
            'kind' => 'termination',
            'effective_date' => '2026-06-30',
            'reason' => 'Synthetic counterparty gave notice by letter',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertCreated()
            ->assertJsonPath('contract.id', $contract->public_id)
            ->assertJsonPath('contract.terminates_on', '2026-06-30')
            ->assertJsonPath('contract.status', 'expiring')
            ->assertJsonPath('instrument.kind', 'termination')
            ->assertJsonPath('instrument.source', 'recorded')
            ->assertJsonPath('instrument.source_label', 'Recorded — not signed')
            ->assertJsonPath('instrument.note', 'Synthetic counterparty gave notice by letter')
            ->assertJsonPath('instrument.sequence', 2)
            ->assertJsonPath('instrument.executed_at', '2026-06-15T00:00:00+00:00')
            ->assertJsonPath('instrument.effective_at', '2026-06-30T00:00:00+00:00')
            ->assertJsonPath('instrument.imported_record', null)
            ->assertJsonPath('instrument.envelope_id', null);

        $instrument = ContractInstrument::query()->where('public_id', $response->json('instrument.id'))->sole();
        $this->assertSame(InstrumentSource::Recorded, $instrument->source);
        $this->assertSame(0, ImportedRecord::query()->where('source_system', NoticeRecorder::SOURCE_SYSTEM)->count());

        $attached = AuditEvent::query()->where('action', ContractRecorder::INSTRUMENT_ATTACHED)->where('subject_id', (string) $instrument->getKey())->sole();
        $this->assertSame('recorded', $attached->payload['source'] ?? null);
        $this->assertSame('Synthetic counterparty gave notice by letter', $attached->payload['reason'] ?? null);
        $this->assertSame(1, AuditEvent::query()->where('action', TermsRecorder::TERMS_SET)->count());

        $this->travelTo(CarbonImmutable::parse('2026-07-01 08:00:00', 'UTC'));
        $this->artisan('esign:contracts:refresh-status')->assertSuccessful();

        $this->assertSame(ContractStatus::Terminated, $contract->refresh()->status);
    }

    public function test_the_letter_is_kept_and_can_be_read_back(): void
    {
        $contract = $this->importedContract('N-2');
        $pdf = ImportScenario::pdf('notice-letter');

        $response = $this->postJson($this->noticesUrl($contract), [
            'kind' => 'notice',
            'effective_date' => '2026-06-20',
            'given_date' => '2026-06-10',
            'reason' => 'Synthetic change of address notice',
            'document' => base64_encode($pdf),
            'file_name' => 'synthetic-notice.pdf',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertCreated()
            ->assertJsonPath('instrument.kind', 'notice')
            ->assertJsonPath('instrument.executed_at', '2026-06-10T00:00:00+00:00')
            ->assertJsonPath('instrument.imported_record.sha256', hash('sha256', $pdf))
            ->assertJsonPath('instrument.imported_record.file_name', 'synthetic-notice.pdf')
            ->assertJsonPath('instrument.imported_record.source.system', NoticeRecorder::SOURCE_SYSTEM)
            // A notice is not a term: nothing about when the contract ends has changed.
            ->assertJsonPath('contract.terminates_on', null)
            ->assertJsonPath('contract.status', 'active');

        $this->get('/api/v1/contracts/'.$contract->public_id.'/instruments/'.$response->json('instrument.id').'/document', $this->headers([Scope::ContractsRead]))
            ->assertOk()
            ->assertStreamedContent($pdf);
    }

    public function test_a_non_renewal_notice_stops_an_auto_renewing_contract_at_its_term_end(): void
    {
        $contract = $this->importedContract('N-3');
        $this->postJson($this->termsUrl($contract), [
            'terms' => ['effective_date' => '2025-02-01', 'term_end' => '2026-07-31', 'auto_renew' => true, 'renewal_term_months' => 12, 'notice_period_days' => 30],
            'note' => 'Synthetic renewal terms',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertOk()
            ->assertJsonPath('current_term_end', '2026-07-31')
            ->assertJsonPath('ends_on', null);

        $this->postJson($this->noticesUrl($contract), [
            'kind' => 'non_renewal_notice',
            'effective_date' => '2026-06-15',
            'reason' => 'Synthetic decision not to renew',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertCreated()
            ->assertJsonPath('contract.ends_on', '2026-07-31')
            ->assertJsonPath('instrument.kind', 'non_renewal_notice');

        $this->travelTo(CarbonImmutable::parse('2026-08-01 08:00:00', 'UTC'));
        $this->artisan('esign:contracts:refresh-status')->assertSuccessful();

        $this->assertSame(ContractStatus::Expired, $contract->refresh()->status);
    }

    public function test_a_notice_is_placed_by_the_day_it_was_given_and_flags_are_re_evaluated(): void
    {
        $contract = $this->importedContract('N-4');
        $this->importInto($contract, 'N-4-amendment', '2026-09-01');

        // A termination effective before the amendment that came after it: messy, so flagged.
        $this->postJson($this->noticesUrl($contract), [
            'kind' => 'termination',
            'effective_date' => '2026-08-01',
            'given_date' => '2026-05-01',
            'reason' => 'Synthetic termination letter',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertCreated()
            ->assertJsonPath('instrument.sequence', 2)
            ->assertJsonPath('contract.instruments.2.kind', 'amendment')
            ->assertJsonPath('contract.flags.0.flag', ContractFlag::HistoryNeedsReview->value);
    }

    public function test_changing_terms_re_evaluates_the_flags(): void
    {
        $contract = $this->importedContract('N-8');
        $this->importInto($contract, 'N-8-amendment', '2026-09-01');

        $termination = (string) $this->postJson($this->noticesUrl($contract), [
            'kind' => 'termination',
            'effective_date' => '2026-12-31',
            'reason' => 'Synthetic termination letter',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertCreated()
            ->assertJsonPath('contract.flags', [])
            ->json('instrument.id');

        // Brought forward to before the amendment took effect: a history that cannot have happened.
        $this->postJson('/api/v1/contracts/'.$contract->public_id.'/instruments/'.$termination.'/terms', [
            'terms' => ['termination_effective_date' => '2026-08-01'],
            'note' => 'Synthetic correction',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertOk()
            ->assertJsonPath('terminates_on', '2026-08-01')
            ->assertJsonPath('flags.0.flag', ContractFlag::HistoryNeedsReview->value);

        $this->postJson('/api/v1/contracts/'.$contract->public_id.'/instruments/'.$termination.'/terms', [
            'terms' => ['termination_effective_date' => '2026-12-31'],
            'note' => 'Synthetic correction undone',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertOk()
            ->assertJsonPath('flags', []);
    }

    public function test_invalid_notices_are_a_422_naming_each_field_and_nothing_is_written(): void
    {
        $contract = $this->importedContract('N-5');
        $instruments = ContractInstrument::query()->count();

        $response = $this->postJson($this->noticesUrl($contract), [
            'kind' => 'amendment',
            'effective_date' => '2026-02-30',
            'given_date' => 'yesterday',
            'reason' => 'Synthetic',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');

        $this->assertEqualsCanonicalizing(['kind', 'effective_date', 'given_date'], array_keys((array) $response->json('error.details.fields')));

        $response = $this->postJson($this->noticesUrl($contract), ['kind' => 'notice', 'effective_date' => '2026-07-01', 'reason' => '   '], $this->headers([Scope::ContractsWrite]))
            ->assertUnprocessable();
        $this->assertSame(['reason'], array_keys((array) $response->json('error.details.fields')));

        $this->postJson($this->noticesUrl($contract), [
            'kind' => 'termination',
            'effective_date' => '2026-07-01',
            'reason' => 'Synthetic',
            'document' => base64_encode('not a pdf'),
        ], $this->headers([Scope::ContractsWrite]))
            ->assertUnprocessable();

        $this->assertSame($instruments, ContractInstrument::query()->count());
    }

    public function test_recording_needs_contracts_write_and_another_tenants_contract_is_a_404(): void
    {
        $contract = $this->importedContract('N-6');
        $body = ['kind' => 'notice', 'effective_date' => '2026-07-01', 'reason' => 'Synthetic'];

        $this->postJson($this->noticesUrl($contract), $body, $this->headers([Scope::ContractsRead]))->assertForbidden();

        $other = NativeApiScenario::create();
        $this->postJson($this->noticesUrl($contract), $body, NativeApiScenario::headers($other->credential([Scope::ContractsWrite])))
            ->assertNotFound();

        $this->assertSame(1, ContractInstrument::query()->count());
    }

    public function test_the_contract_page_records_a_notice_with_an_uploaded_letter_and_the_auditor_cannot(): void
    {
        $contract = $this->importedContract('N-7');
        $workspace = $this->scenario->workspace;
        $url = '/workspaces/'.$workspace->public_id.'/contracts/'.$contract->public_id.'/notices';
        $sender = DocumentWorkspace::memberOf($workspace, WorkspaceRole::Sender);
        $auditor = DocumentWorkspace::memberOf($workspace, WorkspaceRole::Auditor);
        $body = [
            'kind' => 'termination',
            'effective_date' => '2026-12-31',
            'reason' => 'Synthetic termination for convenience',
            'file' => DocumentWorkspace::uploadOfBytes(ImportScenario::pdf('web-notice'), 'synthetic-letter.pdf'),
        ];

        $this->actingAs($auditor)->post($url, $body, ['Accept' => 'application/json'])->assertForbidden();

        // A letter that is not a PDF is refused by the request's allowlist before any bytes are
        // read, and nothing is recorded.
        $this->actingAs($sender)
            ->post($url, ['file' => DocumentWorkspace::uploadOfBytes('Synthetic plain text, not a PDF', 'synthetic-letter.txt')] + $body, ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file' => 'Only a PDF can be attached as the notice letter. The file you sent is not a PDF.']);
        $this->assertSame(1, $contract->instruments()->count());

        $this->actingAs($sender)
            ->post($url, $body, ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('contract.terminates_on', '2026-12-31')
            ->assertJsonPath('contract.instruments.1.source', 'recorded')
            ->assertJsonPath('contract.instruments.1.imported_record.file_name', 'synthetic-letter.pdf');

        $this->assertSame('user', AuditEvent::query()->where('action', ContractRecorder::INSTRUMENT_ATTACHED)->latest('id')->firstOrFail()->actor_type);

        $this->actingAs($sender)
            ->post($url, ['kind' => 'termination', 'effective_date' => '2026-12-31'], ['Accept' => 'application/json'])
            ->assertUnprocessable();
    }

    private function importedContract(string $sourceId): Contract
    {
        $id = (string) $this->postJson('/api/v1/contracts/import', ImportScenario::body($sourceId), $this->headers([Scope::ContractsWrite]))
            ->assertCreated()
            ->json('contract.id');

        return Contract::query()->where('public_id', $id)->sole();
    }

    private function importInto(Contract $contract, string $sourceId, string $date): void
    {
        $this->postJson('/api/v1/contracts/import', ImportScenario::body($sourceId, [
            'kind' => 'amendment',
            'contract_id' => $contract->public_id,
            'executed_date' => $date,
            'effective_date' => $date,
            'title' => null,
        ]), $this->headers([Scope::ContractsWrite]))->assertCreated();
    }

    private function noticesUrl(Contract $contract): string
    {
        return '/api/v1/contracts/'.$contract->public_id.'/notices';
    }

    private function termsUrl(Contract $contract): string
    {
        return '/api/v1/contracts/'.$contract->public_id.'/instruments/'.$contract->instruments()->sole()->public_id.'/terms';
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

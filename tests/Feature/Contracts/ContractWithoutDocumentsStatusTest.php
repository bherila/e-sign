<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Status\ContractStatusRefresher;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\DocumentWorkspace;
use Tests\Support\ImportScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * A contract left with no documents reads `no_documents`, not `active`: it holds nothing, so it
 * has no terms and nothing about it is in force (docs/contracts/README.md, "Moving a document").
 * It goes in when the last document is moved out and comes out, to whatever its terms say, when
 * one is moved back or attached; each transition is a status change in its history, and the
 * status is listed and filtered like any other.
 */
final class ContractWithoutDocumentsStatusTest extends TestCase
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

    public function test_moving_the_last_document_out_and_back_goes_into_and_out_of_no_documents(): void
    {
        // Ends 2026-07-01, inside the lead time: expiring, with an end date.
        $from = $this->contract('ND-A', ['contract_reference' => 'ND-A', 'terms' => ['term_end' => '2026-07-01', 'auto_renew' => false]]);
        $to = $this->contract('ND-B', ['contract_reference' => 'ND-B']);
        $this->assertSame(ContractStatus::Expiring, $from->status);
        $document = $from->instruments()->sole()->public_id;

        $this->move($from, $document, $to)
            ->assertOk()
            ->assertJsonPath('from.status', 'no_documents')
            ->assertJsonPath('from.ends_on', null)
            ->assertJsonPath('from.current_term_end', null)
            ->assertJsonPath('from.ended_at', null)
            ->assertJsonPath('to.status', 'expiring');

        $from->refresh();
        $this->assertSame(ContractStatus::NoDocuments, $from->status);
        $this->assertFalse($from->status->hasEnded());
        $this->assertSame(['expiring', 'no_documents'], $this->statusChange($from, 0));

        // Listed and filtered like any other status; not something that needs a decision soon.
        $headers = $this->headers([Scope::ContractsRead]);
        $this->getJson('/api/v1/contracts?status=no_documents', $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $from->public_id)
            ->assertJsonPath('data.0.instrument_count', 0);
        $this->assertNotContains($from->public_id, array_column($this->getJson('/api/v1/contracts?status=active,expiring', $headers)->json('data'), 'id'));
        $this->assertNotContains($from->public_id, array_column($this->getJson('/api/v1/contracts?expiring_before=2027-12-31', $headers)->json('data'), 'id'));

        // The daily refresh leaves it where it is and records nothing more.
        $this->artisan('esign:contracts:refresh-status')->assertSuccessful();
        $this->assertSame(ContractStatus::NoDocuments, $from->refresh()->status);
        $this->assertCount(1, $this->statusChanges($from));

        // Moved back, its terms come with the document and the status is theirs again.
        $this->move($to, $document, $from)
            ->assertOk()
            ->assertJsonPath('to.status', 'expiring')
            ->assertJsonPath('to.ends_on', '2026-07-01');

        $this->assertSame(ContractStatus::Expiring, $from->refresh()->status);
        $this->assertSame(['no_documents', 'expiring'], $this->statusChange($from, 1));
    }

    public function test_a_document_attached_to_a_contract_with_none_brings_it_out(): void
    {
        $empty = $this->contract('ND-C', ['contract_reference' => 'ND-C']);
        $other = $this->contract('ND-D', ['contract_reference' => 'ND-D']);
        $this->move($empty, $empty->instruments()->sole()->public_id, $other)->assertOk();
        $this->assertSame(ContractStatus::NoDocuments, $empty->refresh()->status);

        $this->postJson('/api/v1/contracts/import', ImportScenario::body('ND-C-2', [
            'kind' => 'amendment',
            'contract_id' => $empty->public_id,
            'executed_date' => '2025-06-01',
            'effective_date' => '2025-06-01',
            'title' => null,
        ]), $this->headers([Scope::ContractsWrite]))->assertCreated()->assertJsonPath('contract.status', 'active');

        $this->assertSame(ContractStatus::Active, $empty->refresh()->status);
        $this->assertSame(['no_documents', 'active'], $this->statusChange($empty, 1));
    }

    public function test_the_daily_refresh_gives_a_contract_emptied_before_this_status_existed_its_own(): void
    {
        // What an earlier release left behind: emptied by a move, and stored as `active`.
        $emptied = $this->contract('ND-E', ['contract_reference' => 'ND-E']);
        $other = $this->contract('ND-F', ['contract_reference' => 'ND-F']);
        $this->move($emptied, $emptied->instruments()->sole()->public_id, $other)->assertOk();
        DB::table('contracts')->where('id', $emptied->getKey())->update(['status' => ContractStatus::Active->value]);

        $this->artisan('esign:contracts:refresh-status')->assertSuccessful();

        $this->assertSame(ContractStatus::NoDocuments, $emptied->refresh()->status);
        $this->assertSame(ContractStatus::Active, $other->refresh()->status);
        $this->assertFalse(app(ContractStatusRefresher::class)->refresh($emptied)->changed, 'Idempotent once there.');
    }

    public function test_the_contracts_page_offers_it_as_a_status(): void
    {
        $response = $this->actingAs(DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Auditor))
            ->get('/workspaces/'.$this->scenario->workspace->public_id.'/contracts')
            ->assertOk();

        $statuses = array_column((array) $response->viewData('page')['statuses'], 'value');
        $this->assertSame(['pending', 'active', 'expiring', 'expired', 'terminated', 'no_documents'], $statuses);
        $this->assertContains(['value' => 'no_documents', 'label' => 'No documents'], $response->viewData('page')['statuses']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function contract(string $sourceId, array $overrides = []): Contract
    {
        $id = (string) $this->postJson('/api/v1/contracts/import', ImportScenario::body($sourceId, $overrides + [
            'executed_date' => '2025-01-10',
            'effective_date' => '2025-01-10',
        ]), $this->headers([Scope::ContractsWrite]))->assertCreated()->json('contract.id');

        return Contract::query()->where('public_id', $id)->sole();
    }

    private function move(Contract $from, string $instrumentId, Contract $to): TestResponse
    {
        return $this->postJson(
            '/api/v1/contracts/'.$from->public_id.'/instruments/'.$instrumentId.'/move',
            ['to_contract_id' => $to->public_id, 'reason' => 'Synthetic: filed under the wrong contract'],
            $this->headers([Scope::ContractsWrite, Scope::ContractsRead]),
        );
    }

    /** @return list<AuditEvent> */
    private function statusChanges(Contract $contract): array
    {
        return AuditEvent::query()
            ->where('action', ContractStatusRefresher::STATUS_CHANGED)
            ->where('subject_id', (string) $contract->getKey())
            ->where(static fn ($query) => $query->where('payload->from', 'no_documents')->orWhere('payload->to', 'no_documents'))
            ->orderBy('id')
            ->get()
            ->all();
    }

    /** @return array{0: string, 1: string} From and to of the nth change into or out of `no_documents`. */
    private function statusChange(Contract $contract, int $nth): array
    {
        $event = $this->statusChanges($contract)[$nth] ?? null;
        $this->assertNotNull($event, 'No status change #'.$nth.' into or out of no_documents was recorded.');

        return [(string) $event->payload['from'], (string) $event->payload['to']];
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

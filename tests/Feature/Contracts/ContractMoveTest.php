<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\ContractLegalHold;
use App\Domain\Contracts\Enums\ContractFlag;
use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Lifecycle\ContractChangeRefused;
use App\Domain\Contracts\Lifecycle\InstrumentMover;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractInstrumentMove;
use App\Domain\Contracts\Models\ContractTerm;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\DocumentWorkspace;
use Tests\Support\ImportScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * Moving an instrument from one contract to another in the workspace (docs/contracts/README.md,
 * "Moving a document"): an audited, append-only event; both histories renumbered in date order;
 * terms, status and flags worked out again on both sides; refused under legal hold; and a
 * contract left with nothing is flagged, never deleted.
 */
final class ContractMoveTest extends TestCase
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

    public function test_an_instrument_moves_in_date_order_and_both_histories_are_renumbered(): void
    {
        $from = $this->contract('M-A', '2025-01-10', ['contract_reference' => 'SYN-A']);
        $moving = $this->attach($from, 'M-A-1', '2025-06-01');
        $staying = $this->attach($from, 'M-A-2', '2025-09-01');
        $to = $this->contract('M-B', '2025-03-01', ['contract_reference' => 'SYN-B']);
        $later = $this->attach($to, 'M-B-1', '2025-12-01');

        $this->move($from, $moving, ['to_contract_reference' => 'SYN-B', 'reason' => 'Synthetic: filed under the wrong customer'])
            ->assertOk()
            ->assertJsonPath('move.instrument_id', $moving)
            ->assertJsonPath('move.from_contract_id', $from->public_id)
            ->assertJsonPath('move.from_sequence', 2)
            ->assertJsonPath('move.to_contract_id', $to->public_id)
            ->assertJsonPath('move.to_sequence', 2)
            ->assertJsonPath('move.reason', 'Synthetic: filed under the wrong customer')
            ->assertJsonPath('from.id', $from->public_id)
            ->assertJsonCount(2, 'from.instruments')
            ->assertJsonPath('from.instruments.1.id', $staying)
            ->assertJsonPath('from.instruments.1.sequence', 2)
            ->assertJsonPath('to.instruments.1.id', $moving)
            ->assertJsonPath('to.instruments.2.id', $later)
            ->assertJsonPath('to.instruments.2.sequence', 3);

        $move = ContractInstrumentMove::query()->sole();
        $this->assertSame($from->getKey(), $move->from_contract_id);
        $this->assertSame($to->getKey(), $move->to_contract_id);
        $this->assertSame('integration.native credential', mb_substr((string) $move->moved_by_label, 0, 29));

        $out = AuditEvent::query()->where('action', InstrumentMover::MOVED_OUT)->sole();
        $in = AuditEvent::query()->where('action', InstrumentMover::MOVED_IN)->sole();
        $this->assertSame((string) $from->getKey(), $out->subject_id);
        $this->assertSame((string) $to->getKey(), $in->subject_id);
        $this->assertSame($move->public_id, $out->payload['move'] ?? null);
        $this->assertEquals(['from' => 3, 'to' => 2], $out->payload['renumbered'][$staying] ?? null);
        $this->assertEquals(['from' => 2, 'to' => 3], $in->payload['renumbered'][$later] ?? null);

        // The move is history, not an edit.
        $this->expectException(RuntimeException::class);
        $move->reason = 'rewritten';
        $move->save();
    }

    public function test_terms_follow_the_instrument_that_set_them(): void
    {
        $from = $this->contract('T-A', '2025-01-10');
        $moving = $this->attach($from, 'T-A-1', '2025-06-01');
        $to = $this->contract('T-B', '2025-03-01');

        $this->postJson('/api/v1/contracts/'.$from->public_id.'/instruments/'.$moving.'/terms', [
            'terms' => ['term_end' => '2026-07-01'],
            'note' => 'Synthetic term from the amendment',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertOk()
            ->assertJsonPath('status', 'expiring')
            ->assertJsonPath('ends_on', '2026-07-01');

        $this->move($from, $moving, ['to_contract_id' => $to->public_id, 'reason' => 'Synthetic'])
            ->assertOk()
            ->assertJsonPath('from.ends_on', null)
            ->assertJsonPath('from.status', 'active')
            ->assertJsonPath('from.terms.term_end.value', null)
            ->assertJsonPath('to.ends_on', '2026-07-01')
            ->assertJsonPath('to.status', 'expiring')
            ->assertJsonPath('to.terms.term_end.instrument_id', $moving)
            ->assertJsonPath('to.term_history.0.instrument_id', $moving);

        $this->assertSame(ContractStatus::Expiring, $to->refresh()->status);
        $this->assertSame(ContractStatus::Active, $from->refresh()->status);
    }

    public function test_terms_for_an_instrument_that_moved_after_it_was_found_are_refused_and_write_nothing(): void
    {
        $from = $this->contract('R-A', '2025-01-10');
        $moving = $this->attach($from, 'R-A-1', '2025-06-01');
        $to = $this->contract('R-B', '2025-03-01');

        // A terms request found the instrument in its first contract; a move commits before the
        // request takes its locks.
        $found = ContractInstrument::query()->where('public_id', $moving)->sole();
        $this->move($from, $moving, ['to_contract_id' => $to->public_id, 'reason' => 'Synthetic'])->assertOk();
        $before = ContractTerm::query()->count();

        try {
            app(TermsRecorder::class)->set($found, ['term_end' => '2026-07-01'], null, AuditActor::console('test'));
            $this->fail('Terms for a moved instrument must be refused.');
        } catch (ContractChangeRefused $refused) {
            $this->assertSame(ContractChangeRefused::MOVED, $refused->reason);
        }

        $this->assertSame($before, ContractTerm::query()->count());
        $this->assertSame(0, AuditEvent::query()->where('action', TermsRecorder::TERMS_SET)->count());
        $this->assertNull($to->refresh()->ends_on);

        // A second move made from the contract it has already left is refused the same way.
        $third = $this->contract('R-C', '2025-02-01');

        try {
            app(InstrumentMover::class)->move($found, $third, 'Synthetic', AuditActor::console('test'));
            $this->fail('A move from a contract the instrument has left must be refused.');
        } catch (ContractChangeRefused $refused) {
            $this->assertSame(ContractChangeRefused::MOVED, $refused->reason);
        }

        $this->assertSame(1, ContractInstrumentMove::query()->count());
        $this->assertSame($to->getKey(), $found->refresh()->contract_id);

        // Asked of the contract it is in now, the same terms are accepted.
        $this->postJson('/api/v1/contracts/'.$to->public_id.'/instruments/'.$moving.'/terms', [
            'terms' => ['term_end' => '2026-07-01'],
            'note' => 'Synthetic term, set where the document is now',
        ], $this->headers([Scope::ContractsWrite]))
            ->assertOk()
            ->assertJsonPath('ends_on', '2026-07-01');
    }

    public function test_a_contract_left_with_nothing_is_flagged_and_kept_and_the_target_is_flagged_for_review(): void
    {
        $from = $this->contract('E-A', '2025-01-10');
        $original = $from->instruments()->sole()->public_id;
        $to = $this->contract('E-B', '2025-03-01');

        $this->move($from, $original, ['to_contract_id' => $to->public_id, 'reason' => 'Synthetic duplicate contract'])
            ->assertOk()
            ->assertJsonCount(0, 'from.instruments')
            ->assertJsonPath('from.flags.0.flag', ContractFlag::NoDocuments->value)
            ->assertJsonPath('to.flags.0.flag', ContractFlag::HistoryNeedsReview->value);

        $this->assertNotNull(Contract::query()->find($from->getKey()));
        $this->assertArrayHasKey(ContractFlag::NoDocuments->value, $from->refresh()->raisedFlags());

        // Moving it back clears the flag.
        $this->move($to, $original, ['to_contract_id' => $from->public_id, 'reason' => 'Synthetic: it was not a duplicate'])
            ->assertOk()
            ->assertJsonPath('from.flags', [])
            ->assertJsonPath('to.flags', []);

        $this->assertSame(2, ContractInstrumentMove::query()->count());
    }

    public function test_a_legal_hold_on_either_contract_refuses_the_move(): void
    {
        $from = $this->contract('H-A', '2025-01-10');
        $moving = $this->attach($from, 'H-A-1', '2025-06-01');
        $to = $this->contract('H-B', '2025-03-01');
        $holds = app(ContractLegalHold::class);

        foreach ([$from, $to] as $held) {
            $holds->place($held, 'Synthetic litigation hold', AuditActor::system('tests'));

            $this->move($from, $moving, ['to_contract_id' => $to->public_id, 'reason' => 'Synthetic'])
                ->assertConflict()
                ->assertJsonPath('error.details.reason', 'legal_hold')
                ->assertJsonPath('error.details.contract_id', $held->public_id);

            $holds->release($held->refresh(), 'Synthetic release', AuditActor::system('tests'));
        }

        $this->assertSame(0, ContractInstrumentMove::query()->count());
        $this->assertSame($from->getKey(), ContractInstrument::query()->where('public_id', $moving)->sole()->contract_id);
    }

    public function test_refusals_name_what_is_wrong_and_move_nothing(): void
    {
        $from = $this->contract('R-A', '2025-01-10');
        $moving = $this->attach($from, 'R-A-1', '2025-06-01');
        $to = $this->contract('R-B', '2025-03-01');
        $other = NativeApiScenario::create();
        $foreign = (string) $this->postJson('/api/v1/contracts/import', ImportScenario::body('R-X'), NativeApiScenario::headers($other->credential([Scope::ContractsWrite])))
            ->assertCreated()
            ->json('contract.id');

        $this->move($from, $moving, ['to_contract_id' => $from->public_id, 'reason' => 'Synthetic'])
            ->assertConflict()
            ->assertJsonPath('error.details.reason', 'same_contract');

        $response = $this->move($from, $moving, ['to_contract_id' => $foreign, 'reason' => 'Synthetic'])->assertUnprocessable();
        $this->assertArrayHasKey('to_contract_id', (array) $response->json('error.details.fields'));

        $response = $this->move($from, $moving, ['reason' => 'Synthetic'])->assertUnprocessable();
        $this->assertArrayHasKey('to_contract_id', (array) $response->json('error.details.fields'));

        $response = $this->move($from, $moving, ['to_contract_id' => $to->public_id])->assertUnprocessable();
        $this->assertArrayHasKey('reason', (array) $response->json('error.details.fields'));

        // The instrument is looked up in the contract named in the path.
        $this->move($to, $moving, ['to_contract_id' => $from->public_id, 'reason' => 'Synthetic'])->assertNotFound();

        // Another tenant cannot see either contract.
        $this->postJson(
            '/api/v1/contracts/'.$from->public_id.'/instruments/'.$moving.'/move',
            ['to_contract_id' => $to->public_id, 'reason' => 'Synthetic'],
            NativeApiScenario::headers($other->credential([Scope::ContractsWrite])),
        )->assertNotFound();

        $this->postJson(
            '/api/v1/contracts/'.$from->public_id.'/instruments/'.$moving.'/move',
            ['to_contract_id' => $to->public_id, 'reason' => 'Synthetic'],
            $this->headers([Scope::ContractsRead]),
        )->assertForbidden();

        $this->assertSame(0, ContractInstrumentMove::query()->count());
    }

    public function test_the_contract_page_moves_a_document_by_reference_and_the_auditor_cannot(): void
    {
        $from = $this->contract('W-A', '2025-01-10');
        $moving = $this->attach($from, 'W-A-1', '2025-06-01');
        $to = $this->contract('W-B', '2025-03-01', ['contract_reference' => 'SYN-W-B']);
        $workspace = $this->scenario->workspace;
        $url = '/workspaces/'.$workspace->public_id.'/contracts/'.$from->public_id.'/instruments/'.$moving.'/move';
        $body = ['to_contract' => 'SYN-W-B', 'reason' => 'Synthetic: belongs to the other agreement'];

        $this->actingAs(DocumentWorkspace::memberOf($workspace, WorkspaceRole::Auditor))->postJson($url, $body)->assertForbidden();

        $sender = DocumentWorkspace::memberOf($workspace, WorkspaceRole::Sender);
        $this->actingAs($sender)
            ->postJson($url, $body)
            ->assertOk()
            ->assertJsonCount(1, 'contract.instruments')
            ->assertJsonPath('movedTo.id', $to->public_id)
            ->assertJsonPath('movedTo.url', route('contracts.show', ['workspace' => $workspace->public_id, 'contract' => $to->public_id]));

        $this->assertSame('user', ContractInstrumentMove::query()->sole()->moved_by_type);

        // By id too, in either case.
        $back = '/workspaces/'.$workspace->public_id.'/contracts/'.$to->public_id.'/instruments/'.$moving.'/move';
        $this->actingAs($sender)
            ->postJson($back, ['to_contract' => strtolower($from->public_id), 'reason' => 'Synthetic: moved back'])
            ->assertOk()
            ->assertJsonPath('movedTo.id', $from->public_id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function contract(string $sourceId, string $date, array $overrides = []): Contract
    {
        $id = (string) $this->postJson('/api/v1/contracts/import', ImportScenario::body($sourceId, $overrides + [
            'executed_date' => $date,
            'effective_date' => $date,
        ]), $this->headers([Scope::ContractsWrite]))->assertCreated()->json('contract.id');

        return Contract::query()->where('public_id', $id)->sole();
    }

    /** Import an amendment into the contract; its instrument id. */
    private function attach(Contract $contract, string $sourceId, string $date): string
    {
        return (string) $this->postJson('/api/v1/contracts/import', ImportScenario::body($sourceId, [
            'kind' => 'amendment',
            'contract_id' => $contract->public_id,
            'executed_date' => $date,
            'effective_date' => $date,
            'title' => null,
        ]), $this->headers([Scope::ContractsWrite]))->assertCreated()->json('instrument.id');
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function move(Contract $from, string $instrumentId, array $body): TestResponse
    {
        return $this->postJson(
            '/api/v1/contracts/'.$from->public_id.'/instruments/'.$instrumentId.'/move',
            $body,
            $this->headers([Scope::ContractsWrite, Scope::ContractsRead]),
        );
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

<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\ContractLegalHold;
use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Enums\ContractFlag;
use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\InstrumentSource;
use App\Domain\Contracts\Jobs\RecordEnvelopeContract;
use App\Domain\Contracts\Lifecycle\EnvelopeContractLinks;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractEnvelopeLink;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ContractScenario;
use Tests\Support\DocumentWorkspace;
use Tests\Support\ImportScenario;
use Tests\Support\NativeApiScenario;
use Tests\Support\SigningFixtures;
use Tests\TestCase;

/**
 * Sending an envelope against an existing contract (docs/contracts/README.md, "Sending against a
 * contract"): the link on the draft, who may set it, and what happens when the envelope
 * completes — attached once, in date order, as the kind it was sent as, and recorded on a
 * contract of its own (and flagged) when the one it named is no longer there.
 */
final class ContractSendAgainstTest extends TestCase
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

    public function test_an_envelope_is_created_against_a_contract_and_reads_back_the_link(): void
    {
        $contract = $this->importedContract('SA-1');
        $headers = $this->headers([Scope::EnvelopesWrite, Scope::EnvelopesRead, Scope::ContractsWrite]);

        $response = $this->postJson('/api/v1/envelopes', $this->envelopeBody([
            'contract' => ['id' => $contract->public_id, 'kind' => 'amendment', 'restates' => true, 'effective_date' => '2026-07-01'],
        ]), $headers)
            ->assertCreated()
            ->assertJsonPath('contract.contract_id', $contract->public_id)
            ->assertJsonPath('contract.kind', 'amendment')
            ->assertJsonPath('contract.restates', true)
            ->assertJsonPath('contract.effective_date', '2026-07-01')
            ->assertJsonPath('contract.instrument_id', null);

        $this->getJson('/api/v1/envelopes/'.$response->json('id'), $headers)
            ->assertOk()
            ->assertJsonPath('contract.kind', 'amendment');

        $linked = AuditEvent::query()->where('action', EnvelopeContractLinks::LINKED)->sole();
        $this->assertSame(Contract::class, $linked->subject_type);
        $this->assertSame((string) $contract->getKey(), $linked->subject_id);
        $this->assertSame($response->json('id'), $linked->payload['envelope'] ?? null);

        // An envelope sent against nothing says so.
        $this->postJson('/api/v1/envelopes', $this->envelopeBody(), $headers)
            ->assertCreated()
            ->assertJsonPath('contract', null);
    }

    public function test_an_envelope_sent_against_nothing_names_the_contract_it_started_once_recorded(): void
    {
        $envelope = ContractScenario::completed($this->scenario->signing);
        $headers = $this->headers([Scope::EnvelopesRead]);

        // Completed, not yet recorded: nothing ties it to a contract.
        $this->getJson('/api/v1/envelopes/'.$envelope->public_id, $headers)
            ->assertOk()
            ->assertJsonPath('contract', null);

        $contract = ContractScenario::contractFor($envelope);
        $instrument = $contract->instruments()->sole();

        $this->getJson('/api/v1/envelopes/'.$envelope->public_id, $headers)
            ->assertOk()
            ->assertJsonPath('contract', [
                'contract_id' => $contract->public_id,
                'kind' => InstrumentKind::Original->value,
                'restates' => false,
                'effective_date' => null,
                'instrument_id' => $instrument->public_id,
                'instrument_contract_id' => $contract->public_id,
            ]);
    }

    public function test_a_contract_is_named_by_reference_and_the_link_is_changed_or_cleared_while_a_draft(): void
    {
        $first = $this->importedContract('SA-2', ['contract_reference' => 'SYN-SA-2']);
        $second = $this->importedContract('SA-3');
        $headers = $this->headers([Scope::EnvelopesWrite, Scope::EnvelopesRead, Scope::ContractsWrite]);

        $id = (string) $this->postJson('/api/v1/envelopes', $this->envelopeBody([
            'contract' => ['reference' => 'SYN-SA-2', 'kind' => 'renewal'],
        ]), $headers)->assertCreated()->assertJsonPath('contract.contract_id', $first->public_id)->json('id');

        $this->patchJson('/api/v1/envelopes/'.$id, ['contract' => ['id' => $second->public_id, 'kind' => 'termination']], $headers)
            ->assertOk()
            ->assertJsonPath('contract.contract_id', $second->public_id)
            ->assertJsonPath('contract.kind', 'termination');

        // Saying nothing about the contract leaves it alone.
        $this->patchJson('/api/v1/envelopes/'.$id, ['title' => 'Synthetic renamed draft'], $headers)
            ->assertOk()
            ->assertJsonPath('contract.contract_id', $second->public_id);

        $this->patchJson('/api/v1/envelopes/'.$id, ['contract' => null], $headers)
            ->assertOk()
            ->assertJsonPath('contract', null);

        $this->assertSame(0, ContractEnvelopeLink::query()->count());
        $this->assertSame(2, AuditEvent::query()->where('action', EnvelopeContractLinks::UNLINKED)->count());
    }

    public function test_sending_against_a_contract_needs_contracts_write(): void
    {
        $contract = $this->importedContract('SA-4');
        $before = Envelope::query()->count();

        $this->postJson('/api/v1/envelopes', $this->envelopeBody([
            'contract' => ['id' => $contract->public_id, 'kind' => 'amendment'],
        ]), $this->headers([Scope::EnvelopesWrite, Scope::EnvelopesRead]))
            ->assertForbidden()
            ->assertJsonPath('error.code', 'insufficient_scope')
            ->assertJsonPath('error.details.required_scope', 'contracts:write');

        $this->assertSame($before, Envelope::query()->count());
    }

    public function test_another_workspaces_contract_an_original_and_a_bad_shape_are_refused(): void
    {
        $foreign = ContractScenario::contractFor(ContractScenario::completed(NativeApiScenario::create()->signing));
        $mine = $this->importedContract('SA-5');
        $headers = $this->headers([Scope::EnvelopesWrite, Scope::EnvelopesRead, Scope::ContractsWrite]);
        $before = Envelope::query()->count();

        $refusals = [
            'contract.id' => ['id' => $foreign->public_id, 'kind' => 'amendment'],
            'contract.kind' => ['id' => $mine->public_id, 'kind' => 'original'],
            'contract.restates' => ['id' => $mine->public_id, 'kind' => 'renewal', 'restates' => true],
            'contract.effective_date' => ['id' => $mine->public_id, 'kind' => 'termination', 'effective_date' => '2026-02-30'],
        ];

        foreach ($refusals as $field => $contract) {
            $response = $this->postJson('/api/v1/envelopes', $this->envelopeBody(['contract' => $contract]), $headers)
                ->assertUnprocessable()
                ->assertJsonPath('error.code', 'validation_failed');

            $this->assertArrayHasKey($field, (array) $response->json('error.details.fields'), $field);
        }

        $this->postJson('/api/v1/envelopes', $this->envelopeBody(['contract' => ['kind' => 'amendment']]), $headers)
            ->assertUnprocessable();

        $this->assertSame($before, Envelope::query()->count());
        $this->assertSame(0, ContractEnvelopeLink::query()->count());
    }

    public function test_the_link_cannot_be_changed_once_the_envelope_is_sent(): void
    {
        $contract = $this->importedContract('SA-6');
        $headers = $this->headers([Scope::EnvelopesWrite, Scope::EnvelopesRead, Scope::ContractsWrite]);
        $envelope = $this->scenario->signing->sent(['field_schema' => SigningFixtures::singleSigner()]);

        $this->patchJson('/api/v1/envelopes/'.$envelope->public_id, ['contract' => ['id' => $contract->public_id, 'kind' => 'amendment']], $headers)
            ->assertStatus(409);

        $this->assertSame(0, ContractEnvelopeLink::query()->count());
    }

    public function test_on_completion_the_envelope_is_attached_to_the_contract_in_date_order(): void
    {
        $contract = $this->importedContract('SA-7');
        $later = $this->importBody('SA-7-later', [
            'kind' => 'amendment',
            'contract_id' => $contract->public_id,
            'executed_date' => '2026-09-01',
            'effective_date' => '2026-09-01',
        ]);

        $envelope = ContractScenario::completedAgainst($this->scenario->signing, [
            'id' => $contract->public_id,
            'kind' => 'amendment',
            'restates' => true,
            'effective_date' => '2026-07-01',
        ], ['title' => 'Synthetic first amendment']);

        $instrument = app(ContractRecorder::class)->recordCompletedEnvelope($envelope, AuditActor::system('tests'));

        $this->assertNotNull($instrument);
        $this->assertSame($contract->getKey(), $instrument->contract_id);
        $this->assertSame(InstrumentKind::Amendment, $instrument->kind);
        $this->assertTrue($instrument->restates);
        $this->assertSame(InstrumentSource::Envelope, $instrument->source);
        $this->assertSame('2026-07-01', $instrument->effective_at?->toDateString());

        // Executed today, it goes between the original and the amendment signed in September.
        $this->assertSame(
            ['original' => 1, $instrument->public_id => 2, $later => 3],
            $this->sequences($contract, $instrument),
        );
        $this->assertSame(1, Contract::query()->count());

        $attached = AuditEvent::query()->where('action', ContractRecorder::INSTRUMENT_ATTACHED)->where('subject_id', (string) $instrument->getKey())->sole();
        $this->assertTrue($attached->payload['sent_against'] ?? false);
        $this->assertSame('Synthetic first amendment', $attached->payload['envelope_title'] ?? null);
        $this->assertEquals(['from' => 2, 'to' => 3], $attached->payload['renumbered'][$later] ?? null);

        $this->getJson('/api/v1/envelopes/'.$envelope->public_id, $this->headers([Scope::EnvelopesRead]))
            ->assertOk()
            ->assertJsonPath('contract.instrument_id', $instrument->public_id)
            ->assertJsonPath('contract.instrument_contract_id', $contract->public_id);
    }

    public function test_recording_twice_or_through_the_job_attaches_once(): void
    {
        $contract = $this->importedContract('SA-8');
        $envelope = ContractScenario::completedAgainst($this->scenario->signing, ['id' => $contract->public_id, 'kind' => 'renewal']);

        $first = app(ContractRecorder::class)->recordCompletedEnvelope($envelope, AuditActor::system('tests'));
        $events = AuditEvent::query()->count();

        $second = app(ContractRecorder::class)->recordCompletedEnvelope($envelope, AuditActor::system('tests'));
        (new RecordEnvelopeContract($envelope->public_id))->handle(app(ContractRecorder::class));

        $this->assertNotNull($first);
        $this->assertTrue($first->is($second));
        $this->assertSame(2, ContractInstrument::query()->where('contract_id', $contract->getKey())->count());
        $this->assertSame($events, AuditEvent::query()->count());
        $this->assertSame(1, Contract::query()->count());
    }

    public function test_a_termination_sent_with_an_effective_date_ends_the_contract_on_that_date(): void
    {
        $contract = $this->importedContract('SA-9');
        $envelope = ContractScenario::completedAgainst($this->scenario->signing, [
            'id' => $contract->public_id,
            'kind' => 'termination',
            'effective_date' => '2026-06-30',
        ]);

        app(ContractRecorder::class)->recordCompletedEnvelope($envelope, AuditActor::system('tests'));

        $this->getJson('/api/v1/contracts/'.$contract->public_id, $this->headers([Scope::ContractsRead]))
            ->assertOk()
            ->assertJsonPath('terminates_on', '2026-06-30')
            ->assertJsonPath('status', 'expiring')
            ->assertJsonPath('terms.termination_effective_date.value', '2026-06-30')
            ->assertJsonPath('instruments.1.kind', 'termination');

        $this->travelTo(CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC'));
        $this->artisan('esign:contracts:refresh-status')->assertSuccessful();

        $this->assertSame(ContractStatus::Terminated, $contract->refresh()->status);
    }

    public function test_a_termination_date_the_terms_refuse_is_audited_and_the_document_is_still_attached(): void
    {
        $contract = $this->importedContract('SA-10');
        $this->postJson(
            '/api/v1/contracts/'.$contract->public_id.'/instruments/'.$contract->instruments()->sole()->public_id.'/terms',
            ['terms' => ['effective_date' => '2025-02-01'], 'note' => 'Synthetic terms'],
            $this->headers([Scope::ContractsWrite]),
        )->assertOk();

        // Before the contract took effect: not a date it can end on.
        $envelope = ContractScenario::completedAgainst($this->scenario->signing, [
            'id' => $contract->public_id,
            'kind' => 'termination',
            'effective_date' => '2025-01-15',
        ]);

        $instrument = app(ContractRecorder::class)->recordCompletedEnvelope($envelope, AuditActor::system('tests'));

        $this->assertSame($contract->getKey(), $instrument?->contract_id);
        $this->assertNull($contract->refresh()->terminates_on);
        $refused = AuditEvent::query()->where('action', ContractRecorder::TERMS_NOT_APPLIED)->sole();
        $this->assertSame($instrument?->public_id, $refused->payload['instrument'] ?? null);
        $this->assertNotEmpty($refused->payload['errors'] ?? []);
    }

    public function test_a_contract_that_is_no_longer_in_the_workspace_gets_a_contract_of_its_own_and_a_flag(): void
    {
        $contract = $this->importedContract('SA-11');
        $foreign = ContractScenario::contractFor(ContractScenario::completed(NativeApiScenario::create()->signing));
        $envelope = ContractScenario::completedAgainst($this->scenario->signing, ['id' => $contract->public_id, 'kind' => 'amendment'], [
            'title' => 'Synthetic stray amendment',
        ]);

        // Nothing the application does takes a contract out of its workspace; this stands in for
        // whatever might, so the recorder's fallback is exercised.
        DB::table('contract_envelope_links')->update(['contract_id' => $foreign->getKey()]);

        $instrument = app(ContractRecorder::class)->recordCompletedEnvelope($envelope, AuditActor::system('tests'));
        $own = $instrument?->contract;

        $this->assertNotNull($own);
        $this->assertFalse($own->is($contract));
        $this->assertFalse($own->is($foreign));
        $this->assertSame($envelope->workspace_id, $own->workspace_id);
        $this->assertSame('Synthetic stray amendment', $own->title);
        $this->assertSame(InstrumentKind::Amendment, $instrument->kind);
        $this->assertStringContainsString('no longer in this workspace', (string) $instrument->note);
        $this->assertArrayHasKey(ContractFlag::OriginalNotOnFile->value, $own->refresh()->raisedFlags());
        $this->assertSame(1, $foreign->instruments()->count());
        $this->assertSame(1, $contract->instruments()->count());

        $fellBack = AuditEvent::query()->where('action', ContractRecorder::LINK_FELL_BACK)->sole();
        $this->assertSame($own->public_id, $fellBack->payload['contract'] ?? null);
    }

    public function test_a_legal_hold_does_not_keep_a_signed_amendment_out(): void
    {
        $contract = $this->importedContract('SA-12');
        app(ContractLegalHold::class)->place($contract, 'Synthetic litigation hold', AuditActor::system('tests'));

        $envelope = ContractScenario::completedAgainst($this->scenario->signing, ['id' => $contract->public_id, 'kind' => 'amendment']);
        $instrument = app(ContractRecorder::class)->recordCompletedEnvelope($envelope, AuditActor::system('tests'));

        $this->assertSame($contract->getKey(), $instrument?->contract_id);
        $this->assertTrue($contract->refresh()->isUnderLegalHold());
    }

    public function test_the_compose_page_offers_the_contract_to_people_who_manage_contracts(): void
    {
        $contract = $this->importedContract('SA-13');
        $workspace = $this->scenario->workspace;
        $sender = DocumentWorkspace::memberOf($workspace, WorkspaceRole::Sender);
        $version = $this->scenario->publishedTemplateVersion(SigningFixtures::singleSigner());
        $url = '/workspaces/'.$workspace->public_id.'/agreements';

        $page = $this->actingAs($sender)->get($url.'/new?contract='.$contract->public_id)
            ->assertOk()
            ->assertSee('Synthetic imported services agreement')
            ->assertSee('non_renewal_notice')
            ->viewData('page');

        // An uploaded PDF or rendered draft returns from the editor by the resume URL, which keeps
        // the contract; without one, the URL is as it was.
        $this->assertStringEndsWith('/new?oneoff=__TEMPLATE__&contract='.$contract->public_id, $page['urls']['resume']);
        $this->assertSame($contract->public_id, $page['contract']['id']);
        $this->assertStringEndsWith('/new?oneoff=__TEMPLATE__', $this->actingAs($sender)->get($url.'/new')->viewData('page')['urls']['resume']);
        $this->assertStringEndsWith(
            '/new?oneoff=__TEMPLATE__',
            $this->actingAs($sender)->get($url.'/new?contract=not-a-contract')->viewData('page')['urls']['resume'],
        );

        // Coming back from the editor with the contract still offers it.
        $this->actingAs($sender)->get($url.'/new?oneoff=tmpl_synthetic&contract='.$contract->public_id)
            ->assertOk()
            ->assertSee('Synthetic imported services agreement');

        $response = $this->actingAs($sender)->postJson($url, [
            'template_version_id' => $version->public_id,
            'title' => 'Synthetic renewal',
            'expires_in_hours' => 72,
            'recipients' => [['id' => 'signer', 'name' => 'Sol Signer', 'email' => 'sol@signer.example.test']],
            'contract' => ['id' => $contract->public_id, 'kind' => 'renewal', 'restates' => false],
        ])->assertCreated();

        $envelope = Envelope::query()->where('public_id', $response->json('envelope.id'))->sole();
        $link = ContractEnvelopeLink::query()->where('envelope_id', $envelope->getKey())->sole();
        $this->assertSame($contract->getKey(), $link->contract_id);
        $this->assertSame(InstrumentKind::Renewal, $link->kind);
        $this->assertSame('user', AuditEvent::query()->where('action', EnvelopeContractLinks::LINKED)->sole()->actor_type);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function importedContract(string $sourceId, array $overrides = []): Contract
    {
        $id = (string) $this->postJson('/api/v1/contracts/import', ImportScenario::body($sourceId, $overrides), $this->headers([Scope::ContractsWrite]))
            ->assertCreated()
            ->json('contract.id');

        return Contract::query()->where('public_id', $id)->sole();
    }

    /**
     * Import into an existing contract; the instrument's id.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function importBody(string $sourceId, array $overrides): string
    {
        return (string) $this->postJson('/api/v1/contracts/import', ImportScenario::body($sourceId, $overrides + ['title' => null]), $this->headers([Scope::ContractsWrite]))
            ->assertCreated()
            ->json('instrument.id');
    }

    /**
     * @return array<string, int> Sequence by instrument id, the original named `original`.
     */
    private function sequences(Contract $contract, ContractInstrument $attached): array
    {
        $sequences = [];

        foreach (ContractInstrument::query()->where('contract_id', $contract->getKey())->orderBy('sequence')->get() as $instrument) {
            $sequences[$instrument->kind === InstrumentKind::Original ? 'original' : $instrument->public_id] = $instrument->sequence;
        }

        $this->assertArrayHasKey($attached->public_id, $sequences);

        return $sequences;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function envelopeBody(array $overrides = []): array
    {
        return $overrides + [
            'document_id' => $this->scenario->signing->document->public_id,
            'field_schema' => SigningFixtures::singleSigner(),
            'title' => 'Synthetic agreement sent against a contract',
            'recipients' => [['id' => 'signer', 'name' => 'Sol Signer', 'email' => 'sol@signer.test']],
        ];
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

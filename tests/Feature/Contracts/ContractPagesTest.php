<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractTerm;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ContractScenario;
use Tests\Support\DocumentWorkspace;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * The contracts pages: every member reads them, the auditor included; an outsider finds
 * nothing; another workspace's contract does not exist here; and the rows are the native API's
 * own resources.
 */
final class ContractPagesTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scenario = NativeApiScenario::create();
        $this->auditor = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Auditor);
    }

    public function test_every_member_sees_the_list_and_an_outsider_finds_nothing(): void
    {
        $workspace = $this->scenario->workspace;

        $this->actingAs($this->auditor)->get($this->listUrl($workspace))->assertOk()->assertSee('id="contracts"', false);
        $this->actingAs(User::factory()->create())->get($this->listUrl($workspace))->assertNotFound();
        $this->get('/logout');
    }

    public function test_the_list_returns_the_same_rows_as_the_api_with_the_same_filters(): void
    {
        $contract = $this->contract(['title' => 'Synthetic page contract']);
        ContractScenario::contractFor(ContractScenario::completed(NativeApiScenario::create()->signing));

        $this->actingAs($this->auditor)
            ->getJson($this->listUrl($this->scenario->workspace).'?status=active&counterparty=SIGNER@EXAMPLE')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $contract->public_id)
            ->assertJsonPath('data.0.title', 'Synthetic page contract');

        $this->actingAs($this->auditor)
            ->getJson($this->listUrl($this->scenario->workspace).'?status=signed')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_the_detail_links_each_instrument_to_its_agreement(): void
    {
        $envelope = ContractScenario::completed($this->scenario->signing, ['title' => 'Synthetic linked contract']);
        $contract = ContractScenario::contractFor($envelope);
        $workspace = $this->scenario->workspace;

        $this->actingAs($this->auditor)->get($this->detailUrl($workspace, $contract))->assertOk()->assertSee('id="contract"', false);

        $instrument = $contract->instruments()->sole();

        $this->actingAs($this->auditor)
            ->getJson($this->detailUrl($workspace, $contract))
            ->assertOk()
            ->assertJsonPath('contract.id', $contract->public_id)
            ->assertJsonPath('contract.instruments.0.kind', 'original')
            ->assertJsonPath('contract.instruments.0.envelope_id', $envelope->public_id)
            ->assertJsonPath('sources.'.$instrument->public_id.'.url', route('agreements.show', [
                'workspace' => $workspace->public_id,
                'envelope' => $envelope->public_id,
            ]))
            ->assertJsonPath('sources.'.$instrument->public_id.'.title', 'Synthetic linked contract');
    }

    public function test_an_agreement_retention_removed_is_listed_without_a_link(): void
    {
        $envelope = ContractScenario::completed($this->scenario->signing);
        $contract = ContractScenario::contractFor($envelope);
        $envelope->delete();

        $instrument = $contract->instruments()->sole();

        $this->actingAs($this->auditor)
            ->getJson($this->detailUrl($this->scenario->workspace, $contract))
            ->assertOk()
            ->assertJsonPath('contract.instruments.0.envelope_id', $envelope->public_id)
            ->assertJsonPath('sources.'.$instrument->public_id, null);
    }

    public function test_an_outsider_or_another_workspaces_contract_finds_nothing(): void
    {
        $contract = $this->contract();
        $theirs = ContractScenario::contractFor(ContractScenario::completed(NativeApiScenario::create()->signing));
        $workspace = $this->scenario->workspace;

        $this->actingAs(User::factory()->create())->get($this->detailUrl($workspace, $contract))->assertNotFound();
        $this->actingAs($this->auditor)->get($this->detailUrl($workspace, $theirs))->assertNotFound();
    }

    public function test_owners_admins_and_senders_record_terms_and_the_auditor_cannot(): void
    {
        $contract = $this->contract();
        $instrument = $contract->instruments()->sole();
        $workspace = $this->scenario->workspace;
        $url = $this->detailUrl($workspace, $contract).'/instruments/'.$instrument->public_id.'/terms';

        $this->actingAs($this->auditor)
            ->getJson($this->detailUrl($workspace, $contract))
            ->assertOk()
            ->assertJsonPath('termsUrlTemplate', null);

        $this->actingAs($this->auditor)
            ->postJson($url, ['terms' => ['term_end' => '2030-12-31'], 'note' => 'Synthetic'])
            ->assertForbidden();
        $this->assertSame(0, ContractTerm::query()->count());

        foreach ([WorkspaceRole::Owner, WorkspaceRole::Admin, WorkspaceRole::Sender] as $index => $role) {
            $member = DocumentWorkspace::memberOf($workspace, $role);

            $this->actingAs($member)
                ->getJson($this->detailUrl($workspace, $contract))
                ->assertOk()
                ->assertJsonPath('termsUrlTemplate', str_replace($instrument->public_id, '__INSTRUMENT__', url($url)));

            $this->actingAs($member)
                ->postJson($url, ['terms' => ['notice_period_days' => 30 + $index], 'note' => 'Synthetic by '.$role->value])
                ->assertOk()
                ->assertJsonPath('contract.terms.notice_period_days.value', 30 + $index)
                ->assertJsonPath('contract.term_history.'.$index.'.set_by.type', 'user');
        }

        $this->assertSame(3, AuditEvent::query()->where('action', TermsRecorder::TERMS_SET)->where('actor_type', 'user')->count());

        $sender = DocumentWorkspace::memberOf($workspace, WorkspaceRole::Sender);
        $this->actingAs($sender)
            ->postJson($url, ['terms' => ['auto_renew' => true], 'note' => 'Synthetic'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonStructure(['error' => ['details' => ['fields' => ['terms.renewal_term_months']]]]);
    }

    public function test_the_list_filters_on_expiring_before_like_the_api(): void
    {
        $soon = $this->contract();
        $this->contract();
        app(TermsRecorder::class)->set(
            $soon->instruments()->sole(),
            ['term_end' => now()->addDays(10)->toDateString()],
            'Synthetic',
            AuditActor::system('tests'),
        );

        $this->actingAs($this->auditor)
            ->getJson($this->listUrl($this->scenario->workspace).'?expiring_before='.now()->addDays(30)->toDateString())
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $soon->public_id)
            ->assertJsonPath('data.0.status', 'expiring');

        $this->actingAs($this->auditor)
            ->getJson($this->listUrl($this->scenario->workspace).'?expiring_before=soon')
            ->assertUnprocessable();
    }

    public function test_the_navigation_offers_contracts_to_every_role(): void
    {
        foreach (WorkspaceRole::cases() as $role) {
            $member = DocumentWorkspace::memberOf($this->scenario->workspace, $role);
            $html = (string) $this->actingAs($member)->get($this->listUrl($this->scenario->workspace))->assertOk()->getContent();

            $this->assertSame(1, preg_match('/data-navigation="([^"]*)"/', $html, $match));
            $navigation = json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5), true, flags: JSON_THROW_ON_ERROR);
            $links = array_column($navigation['current']['links'] ?? [], null, 'label');

            $this->assertArrayHasKey('Contracts', $links, $role->value.' is not offered Contracts.');
            $this->assertTrue($links['Contracts']['active']);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function contract(array $overrides = []): Contract
    {
        return ContractScenario::contractFor(ContractScenario::completed($this->scenario->signing, $overrides));
    }

    private function listUrl(Workspace $workspace): string
    {
        return '/workspaces/'.$workspace->public_id.'/contracts';
    }

    private function detailUrl(Workspace $workspace, Contract $contract): string
    {
        return $this->listUrl($workspace).'/'.$contract->public_id;
    }
}

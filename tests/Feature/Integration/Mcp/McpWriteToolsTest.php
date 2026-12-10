<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Mcp;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\IssuedServiceCredential;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Integration\Mcp\McpToolCatalog;
use App\Domain\Signing\Envelopes\EnvelopeEvent;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportScenario;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\Support\SigningFixtures;
use Tests\TestCase;

/**
 * The write tools (docs/api/mcp-v1.md, "Writing" and "Sending"): drafts are always an agent's to
 * prepare; sending, cancelling and resending reach people and wait for the workspace's "Agents
 * may send envelopes"; every write retries safely on its `idempotency_key`; what a write records
 * in the audit trail says it came through MCP; and a tool sees only its credential's workspace.
 */
final class McpWriteToolsTest extends TestCase
{
    use InteractsWithMcp;
    use RefreshDatabase;

    private const SEND_TOOLS = ['send_envelope', 'cancel_envelope', 'resend_invitation'];

    private NativeApiScenario $scenario;

    private bool $sending = false;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        config(['esign.contracts.timezone' => 'UTC', 'esign.signing.resend_cooldown_minutes' => 10]);
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
    }

    // ------------------------------------------------------------------ the credential's flag

    public function test_with_the_setting_off_the_send_tools_are_absent_and_refused_and_drafts_still_work(): void
    {
        $credential = $this->credential();
        $names = $this->mcpToolNames($credential);

        $this->assertContains('create_draft_from_template', $names);
        $this->assertContains('update_draft', $names);
        // send_envelope stays and asks a person instead (issue #252); cancel and resend go.
        $this->assertSame(['send_envelope'], array_values(array_intersect(self::SEND_TOOLS, $names)));
        $whoami = $this->mcpCall($credential, 'whoami')['structuredContent'];
        $this->assertFalse($whoami['agents_may_send']);
        $this->assertTrue($whoami['agents_may_request_send']);

        $draft = $this->createDraft($credential);
        $this->assertSame('draft', $draft['state']);
        $this->assertSame(
            route('agreements.show', ['workspace' => $this->scenario->workspace->public_id, 'envelope' => $draft['id']]),
            $draft['console_url'],
        );

        $renamed = $this->mcpCall($credential, 'update_draft', ['envelope' => $draft['id'], 'title' => 'Synthetic renamed draft']);
        $this->assertFalse($renamed['isError'], json_encode($renamed));
        $this->assertSame('Synthetic renamed draft', $renamed['structuredContent']['title']);
        // A write's result is its REST response: the envelope as REST shows it.
        $this->assertSame(
            $this->getJson('/api/v1/envelopes/'.$draft['id'], NativeApiScenario::headers($credential))->assertOk()->json(),
            $renamed['structuredContent'],
        );

        $envelope = Envelope::query()->where('public_id', $draft['id'])->sole();
        $recipient = $envelope->recipients()->firstOrFail();
        $calls = [
            'cancel_envelope' => ['envelope' => $draft['id'], 'reason' => 'Synthetic withdrawal', 'idempotency_key' => 'cancel-1'],
            'resend_invitation' => ['envelope' => $draft['id'], 'recipient' => $recipient->public_id],
        ];

        foreach ($calls as $tool => $arguments) {
            $error = $this->mcpToolError($this->mcpCall($credential, $tool, $arguments));

            $this->assertSame('agent_send_disabled', $error['code'], $tool);
            $this->assertStringContainsString('may not cancel', $error['message'], $tool);
        }

        $asked = $this->mcpCall($credential, 'send_envelope', ['envelope' => $draft['id'], 'idempotency_key' => 'send-1']);
        $this->assertFalse($asked['isError'], json_encode($asked));
        $this->assertSame('pending', $asked['structuredContent']['approval']);
        $this->assertSame('pending', $asked['structuredContent']['send_request']['state']);

        $this->assertSame(EnvelopeState::Draft, $envelope->refresh()->state);
        $this->assertNotContains(EnvelopeEvent::Sent->value, $this->scenario->signing->sink->names());
    }

    public function test_with_the_setting_on_the_send_tools_are_listed_and_whoami_says_so(): void
    {
        $this->allowSending();
        $credential = $this->credential();

        $this->assertSame(self::SEND_TOOLS, array_values(array_intersect($this->mcpToolNames($credential), self::SEND_TOOLS)));
        $this->assertTrue($this->mcpCall($credential, 'whoami')['structuredContent']['agents_may_send']);
        $this->assertStringContainsString('send_envelope', (string) $this->mcpInitialize($credential)->json('result.instructions'));

        // The flag gives nothing a credential has no scope for.
        $reader = $this->credential([Scope::McpUse, Scope::EnvelopesRead]);
        $this->assertTrue((bool) $reader->credential->refresh()->mcp_may_send);
        $this->assertFalse($this->mcpCall($reader, 'whoami')['structuredContent']['agents_may_send']);
        $this->assertSame('insufficient_scope', $this->mcpToolError($this->mcpCall($reader, 'send_envelope', [
            'envelope' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
            'idempotency_key' => 'k',
        ]))['code']);

        // And turned off again, the next request no longer offers them.
        $credential->credential->forceFill(['mcp_may_send' => false])->save();
        $this->assertSame(['send_envelope'], array_values(array_intersect($this->mcpToolNames($credential), self::SEND_TOOLS)));
    }

    // ------------------------------------------------------------------ idempotency

    public function test_a_retried_send_sends_once_and_returns_the_same_result(): void
    {
        $this->allowSending();
        $credential = $this->credential();
        $draft = $this->createDraft($credential, ['values' => ['agreement_effective_date' => '2026-07-01']]);

        $first = $this->mcpCall($credential, 'send_envelope', ['envelope' => $draft['id'], 'idempotency_key' => 'send-once']);
        $second = $this->mcpCall($credential, 'send_envelope', ['envelope' => $draft['id'], 'idempotency_key' => 'send-once']);

        $this->assertFalse($first['isError'], json_encode($first));
        $this->assertFalse($second['isError'], json_encode($second));
        $this->assertSame('sent', $first['structuredContent']['state']);
        $this->assertSame($first['structuredContent'], $second['structuredContent']);
        $this->assertSame('buyer@example.test', $first['structuredContent']['recipients'][0]['email']);

        $this->assertSame(1, count(array_keys($this->scenario->signing->sink->names(), EnvelopeEvent::Sent->value, true)));
        $this->assertSame(1, AuditEvent::query()->where('action', 'integration.native.envelope_sent')->count());

        // A new key is a new request, which the envelope's state refuses: it was sent once.
        $this->assertSame('illegal_transition', $this->mcpToolError(
            $this->mcpCall($credential, 'send_envelope', ['envelope' => $draft['id'], 'idempotency_key' => 'send-again']),
        )['code']);
    }

    public function test_the_same_key_with_different_input_is_refused_and_argument_order_does_not_matter(): void
    {
        $this->allowSending();
        $credential = $this->credential();
        $version = $this->scenario->publishedTemplateVersion();

        $first = $this->mcpCall($credential, 'create_draft_from_template', [
            'template_version_id' => $version->public_id,
            'title' => 'Synthetic keyed draft',
            'values' => ['agreement_effective_date' => '2026-07-01'],
            'idempotency_key' => 'draft-1',
        ]);
        // The same input in another order is the same request: replayed, not a second draft.
        $again = $this->mcpCall($credential, 'create_draft_from_template', [
            'idempotency_key' => 'draft-1',
            'values' => ['agreement_effective_date' => '2026-07-01'],
            'title' => 'Synthetic keyed draft',
            'template_version_id' => $version->public_id,
        ]);

        $this->assertFalse($first['isError'], json_encode($first));
        $this->assertSame($first['structuredContent'], $again['structuredContent']);
        $this->assertSame(1, Envelope::query()->where('title', 'Synthetic keyed draft')->count());

        $reused = $this->mcpToolError($this->mcpCall($credential, 'create_draft_from_template', [
            'template_version_id' => $version->public_id,
            'title' => 'A different draft',
            'idempotency_key' => 'draft-1',
        ]));
        $this->assertSame('idempotency_key_reused', $reused['code']);

        // On another tool too: the key names one request, whichever tool made it.
        $other = $this->createDraft($credential, ['values' => ['agreement_effective_date' => '2026-07-01']]);
        $this->assertSame('idempotency_key_reused', $this->mcpToolError(
            $this->mcpCall($credential, 'send_envelope', ['envelope' => $other['id'], 'idempotency_key' => 'draft-1']),
        )['code']);
        $this->assertSame(EnvelopeState::Draft, Envelope::query()->where('public_id', $other['id'])->sole()->state);
    }

    public function test_send_and_cancel_require_a_key_and_cancel_a_reason(): void
    {
        $this->allowSending();
        $credential = $this->credential();
        $draft = $this->createDraft($credential);

        foreach ([
            ['send_envelope', ['envelope' => $draft['id']]],
            ['cancel_envelope', ['envelope' => $draft['id'], 'reason' => 'Synthetic withdrawal']],
            ['cancel_envelope', ['envelope' => $draft['id'], 'idempotency_key' => 'cancel-1']],
        ] as [$tool, $arguments]) {
            $this->mcp($credential, 'tools/call', ['name' => $tool, 'arguments' => $arguments])
                ->assertOk()
                ->assertJsonPath('error.code', -32602);
        }

        $this->assertSame(EnvelopeState::Draft, Envelope::query()->where('public_id', $draft['id'])->sole()->state);
    }

    // ------------------------------------------------------------------ sending against a contract

    public function test_a_draft_sent_against_a_contract_lands_on_it_when_it_completes(): void
    {
        $this->allowSending();
        $credential = $this->credential();
        $contract = $this->importedContract('MCP-1');
        $version = $this->scenario->publishedTemplateVersion(SigningFixtures::singleSigner(), 'Synthetic amendment template');

        $draft = $this->mcpCall($credential, 'create_draft_from_template', [
            'template_version_id' => $version->public_id,
            'title' => 'Synthetic first amendment',
            'recipients' => [['id' => 'signer', 'name' => 'Sol Signer', 'email' => 'sol@signer.test']],
            'contract' => ['id' => $contract->public_id, 'kind' => 'amendment', 'effective_date' => '2026-07-01'],
            'idempotency_key' => 'amendment-draft',
        ]);
        $this->assertFalse($draft['isError'], json_encode($draft));
        $this->assertSame($contract->public_id, $draft['structuredContent']['contract']['contract_id']);
        $this->assertSame('amendment', $draft['structuredContent']['contract']['kind']);

        $sent = $this->mcpCall($credential, 'send_envelope', ['envelope' => $draft['structuredContent']['id'], 'idempotency_key' => 'amendment-send']);
        $this->assertFalse($sent['isError'], json_encode($sent));

        $envelope = Envelope::query()->where('public_id', $draft['structuredContent']['id'])->sole();
        foreach ($envelope->recipients()->get() as $recipient) {
            $this->scenario->signing->signAs($envelope, $recipient->refresh());
        }
        if ($envelope->refresh()->state !== EnvelopeState::Completed) {
            $this->scenario->signing->machine()->markCompleted($envelope, 'artifacts/synthetic-'.$envelope->public_id.'.pdf');
        }

        $instrument = app(ContractRecorder::class)->recordCompletedEnvelope($envelope->refresh(), AuditActor::system('tests'));

        $this->assertNotNull($instrument);
        $this->assertSame($contract->getKey(), $instrument->contract_id);
        $this->assertSame(InstrumentKind::Amendment, $instrument->kind);
        $this->assertSame('2026-07-01', $instrument->effective_at?->toDateString());
        $this->assertSame(1, Contract::query()->count());
    }

    // ------------------------------------------------------------------ audit

    public function test_what_a_write_records_says_it_came_through_mcp(): void
    {
        $this->allowSending();
        $credential = $this->credential();
        $draft = $this->createDraft($credential, ['values' => ['agreement_effective_date' => '2026-07-01']]);

        $this->mcpCall($credential, 'update_draft', ['envelope' => $draft['id'], 'title' => 'Synthetic audited draft']);
        $this->mcpCall($credential, 'send_envelope', ['envelope' => $draft['id'], 'idempotency_key' => 'audit-send']);
        $this->stampInvitations($draft['id']);
        $this->travel(11)->minutes();
        $buyer = $this->scenario->signing->recipient(Envelope::query()->where('public_id', $draft['id'])->sole(), 'buyer');
        $resent = $this->mcpCall($credential, 'resend_invitation', ['envelope' => $draft['id'], 'recipient' => $buyer->public_id]);
        $this->assertFalse($resent['isError'], json_encode($resent));
        $cancelled = $this->mcpCall($credential, 'cancel_envelope', ['envelope' => $draft['id'], 'reason' => 'Synthetic withdrawal', 'idempotency_key' => 'audit-cancel']);
        $this->assertSame('cancelled', $cancelled['structuredContent']['state']);

        $actions = [
            'integration.native.envelope_created',
            'integration.native.envelope_updated',
            'integration.native.envelope_sent',
            'delivery.invitation.resent',
            'integration.native.envelope_cancelled',
        ];

        foreach ($actions as $action) {
            $event = AuditEvent::query()->where('action', $action)->sole();

            $this->assertSame('mcp', $event->payload['via'] ?? null, $action);
            $this->assertSame('integration.native credential '.$credential->credential->prefix, $event->actor_label, $action);
        }

        // A read writes nothing, and the same write over REST says nothing about MCP.
        $rest = $this->postJson('/api/v1/envelopes', [
            'template_version_id' => $this->scenario->publishedTemplateVersion()->public_id,
        ], NativeApiScenario::headers($credential))->assertCreated();
        $restCreated = AuditEvent::query()->where('action', 'integration.native.envelope_created')->where('payload->envelope', $rest->json('id'))->sole();
        $this->assertArrayNotHasKey('via', $restCreated->payload);
    }

    // ------------------------------------------------------------------ contracts, without bytes

    public function test_an_agreement_is_imported_and_a_notice_recorded_through_an_upload_url(): void
    {
        $credential = $this->credential();
        $pdf = ImportScenario::pdf('mcp-import');

        $upload = $this->mcpCall($credential, 'request_upload_url', ['file_name' => 'synthetic-msa.pdf', 'file_size' => strlen($pdf)]);
        $this->assertFalse($upload['isError'], json_encode($upload));
        $this->call('PUT', $upload['structuredContent']['upload_url'], [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)->assertOk();

        $imported = $this->mcpCall($credential, 'import_agreement', [
            'kind' => 'original',
            'executed_date' => '2026-01-10',
            'title' => 'Synthetic master services agreement',
            'counterparties' => [['name' => 'Avery Example', 'email' => 'avery@example.test']],
            'document_id' => $upload['structuredContent']['document_id'],
            'source_system' => 'agent-upload',
            'source_id' => 'MCP-IMPORT-1',
            'idempotency_key' => 'import-1',
        ]);
        $this->assertFalse($imported['isError'], json_encode($imported));
        $contractId = $imported['structuredContent']['contract']['id'];
        $instrumentId = $imported['structuredContent']['instrument']['id'];
        $this->assertSame(hash('sha256', $pdf), $imported['structuredContent']['instrument']['imported_record']['sha256']);

        $terms = $this->mcpCall($credential, 'set_contract_terms', [
            'contract' => $contractId,
            'instrument' => $instrumentId,
            'terms' => ['effective_date' => '2026-01-10', 'term_end' => '2027-01-09'],
            'note' => 'Synthetic: section 2 of the agreement',
        ]);
        $this->assertFalse($terms['isError'], json_encode($terms));
        $this->assertSame(
            $this->getJson('/api/v1/contracts/'.$contractId, NativeApiScenario::headers($credential))->assertOk()->json(),
            $terms['structuredContent'],
        );
        $this->assertSame('2027-01-09', $terms['structuredContent']['current_term_end']);

        $letter = ImportScenario::pdf('mcp-letter');
        $letterUpload = $this->mcpCall($credential, 'request_upload_url', ['file_name' => 'synthetic-letter.pdf', 'file_size' => strlen($letter)]);
        $this->call('PUT', $letterUpload['structuredContent']['upload_url'], [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $letter)->assertOk();

        $notice = $this->mcpCall($credential, 'record_contract_notice', [
            'contract' => $contractId,
            'kind' => 'termination',
            'effective_date' => '2026-09-30',
            'reason' => 'Synthetic: the counterparty gave notice by letter',
            'document_id' => $letterUpload['structuredContent']['document_id'],
        ]);
        $this->assertFalse($notice['isError'], json_encode($notice));
        $this->assertSame('2026-09-30', $notice['structuredContent']['contract']['terminates_on']);
        $this->assertSame('synthetic-letter.pdf', $notice['structuredContent']['instrument']['imported_record']['file_name']);

        $this->get('/api/v1/contracts/'.$contractId.'/instruments/'.$notice['structuredContent']['instrument']['id'].'/document', NativeApiScenario::headers($credential))
            ->assertOk()
            ->assertStreamedContent($letter);

        // Everything this credential recorded came through MCP, and says so.
        $recorded = AuditEvent::query()->where('actor_label', 'integration.native credential '.$credential->credential->prefix)->get();
        $this->assertContains(TermsRecorder::TERMS_SET, $recorded->pluck('action')->all());
        foreach ($recorded as $event) {
            $this->assertSame('mcp', $event->payload['via'] ?? null, $event->action);
        }
    }

    // ------------------------------------------------------------------ tenancy

    public function test_every_id_from_another_workspace_is_not_found(): void
    {
        $this->allowSending();
        $credential = $this->credential();
        $draft = $this->createDraft($credential, ['values' => ['agreement_effective_date' => '2026-07-01']]);
        $sent = $this->createDraft($credential, ['values' => ['agreement_effective_date' => '2026-07-01']]);
        $this->mcpCall($credential, 'send_envelope', ['envelope' => $sent['id'], 'idempotency_key' => 'tenancy-send']);
        $sentEnvelope = Envelope::query()->where('public_id', $sent['id'])->sole();
        $contract = $this->importedContract('MCP-T');
        $instrument = $contract->instruments()->sole();
        $upload = $this->mcpCall($credential, 'request_upload_url', ['file_name' => 'ours.pdf', 'file_size' => 10]);

        $foreignScenario = NativeApiScenario::create();
        $foreign = $foreignScenario->credential([Scope::McpUse, Scope::EnvelopesWrite, Scope::ContractsWrite]);
        $foreign->credential->forceFill(['mcp_may_send' => true])->save();

        $calls = [
            'update_draft' => ['envelope' => $draft['id'], 'title' => 'Hijacked'],
            'send_envelope' => ['envelope' => $draft['id'], 'idempotency_key' => 'foreign-send'],
            'cancel_envelope' => ['envelope' => $sent['id'], 'reason' => 'Hijacked', 'idempotency_key' => 'foreign-cancel'],
            'resend_invitation' => ['envelope' => $sent['id'], 'recipient' => $this->scenario->signing->recipient($sentEnvelope, 'buyer')->public_id],
            'set_contract_terms' => ['contract' => $contract->public_id, 'instrument' => $instrument->public_id, 'terms' => ['term_end' => '2030-01-01'], 'note' => 'Hijacked'],
            'record_contract_notice' => ['contract' => $contract->public_id, 'kind' => 'termination', 'effective_date' => '2026-07-01', 'reason' => 'Hijacked'],
            'import_agreement' => [
                'kind' => 'original',
                'executed_date' => '2026-01-10',
                'title' => 'Hijacked',
                'document_id' => $upload['structuredContent']['document_id'],
                'source_system' => 'agent-upload',
                'source_id' => 'HIJACK',
            ],
        ];

        foreach ($calls as $tool => $arguments) {
            $error = $this->mcpToolError($this->mcpCall($foreign, $tool, $arguments));

            $this->assertSame('not_found', $error['code'], $tool.': '.json_encode($error));
            $this->assertStringNotContainsString($this->scenario->workspace->name, json_encode($error, JSON_THROW_ON_ERROR), $tool);
        }

        // Every write tool that takes an id was tried.
        $withIds = array_keys(array_filter(
            app(McpToolCatalog::class)->tools(),
            static fn ($tool): bool => $tool->writes() && $tool->rest()->pathParameters !== [],
        ));
        $this->assertSame([], array_values(array_diff($withIds, array_keys($calls))));

        $this->assertSame(EnvelopeState::Draft, Envelope::query()->where('public_id', $draft['id'])->sole()->state);
        $this->assertSame(EnvelopeState::Sent, $sentEnvelope->refresh()->state);
        $this->assertSame(1, $contract->instruments()->count());
    }

    /**
     * @param  list<Scope>  $scopes
     */
    private function credential(array $scopes = [Scope::McpUse, Scope::EnvelopesRead, Scope::EnvelopesWrite, Scope::TemplatesRead, Scope::ContractsRead, Scope::ContractsWrite]): IssuedServiceCredential
    {
        $issued = $this->scenario->credential($scopes);

        if ($this->sending) {
            $issued->credential->forceFill(['mcp_may_send' => true])->save();
        }

        return $issued;
    }

    /** Every credential of the workspace, and every one issued from now on, may send (its `mcp_may_send`). */
    private function allowSending(): void
    {
        $this->sending = true;
        ServiceCredential::query()->where('workspace_id', $this->scenario->workspace->getKey())->update(['mcp_may_send' => true]);
    }

    /**
     * A draft from the scenario's two-signer template, through the tool.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> The draft.
     */
    private function createDraft(IssuedServiceCredential $credential, array $arguments = []): array
    {
        $result = $this->mcpCall($credential, 'create_draft_from_template', $arguments + [
            'template_version_id' => $this->scenario->publishedTemplateVersion()->public_id,
        ]);

        $this->assertFalse($result['isError'], json_encode($result));

        return $result['structuredContent'];
    }

    private function importedContract(string $sourceId): Contract
    {
        $id = (string) $this->postJson('/api/v1/contracts/import', ImportScenario::body($sourceId), NativeApiScenario::headers($this->credential([Scope::ContractsWrite])))
            ->assertCreated()
            ->json('contract.id');

        return Contract::query()->where('public_id', $id)->sole();
    }

    /** The scenario records events instead of mailing; stamp the invitation delivery would. */
    private function stampInvitations(string $envelopeId): void
    {
        EnvelopeRecipient::query()
            ->where('envelope_id', Envelope::query()->where('public_id', $envelopeId)->value('id'))
            ->where('state', RecipientState::Active->value)
            ->update(['invited_at' => now()]);
    }
}

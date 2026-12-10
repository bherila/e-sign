<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Mcp;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Delivery\Webhooks\OutboxWriter;
use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Identity\Credentials\IssuedServiceCredential;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Integration\Mcp\McpToolCatalog;
use App\Domain\Preparation\Templates\Models\TemplateVersion;
use App\Domain\Signing\Models\Envelope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use stdClass;
use Tests\Support\ContractScenario;
use Tests\Support\FirmaFacadeScenario;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * Every tool against real data: a completed and sealed envelope, the contract it started, and a
 * published template. A tool's result is the REST response, so each is compared with the same
 * request made over REST with the same credential, and a result that passes is one the server
 * already checked against the tool's output schema.
 *
 * Also: an id from another workspace is `not_found` from every tool that takes one.
 */
class McpToolResultTest extends TestCase
{
    use InteractsWithMcp;
    use RefreshDatabase;

    private FirmaFacadeScenario $scenario;

    private IssuedServiceCredential $credential;

    private Envelope $completed;

    private Contract $contract;

    private TemplateVersion $template;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();

        $this->scenario = FirmaFacadeScenario::create();
        $this->template = $this->scenario->publishedTemplate();
        $this->completed = $this->scenario->completed();
        $this->contract = Contract::query()->whereHas('instruments', fn ($query) => $query->where('envelope_id', $this->completed->getKey()))->first()
            ?? ContractScenario::contractFor($this->completed);

        // The scenario's state machine records into a test sink, so the feed is written here.
        foreach (['signing_request.sent', 'signing_request.completed'] as $event) {
            DB::transaction(fn () => app(OutboxWriter::class)->record($this->scenario->workspace, $event, ['envelope' => $this->completed->public_id]));
        }

        $this->credential = $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead, Scope::TemplatesRead, Scope::ContractsRead]);
    }

    public function test_every_tool_returns_its_rest_response(): void
    {
        $envelope = $this->completed->public_id;
        $contract = $this->contract->public_id;
        $template = $this->template->template->public_id;

        $cases = [
            ['list_envelopes', [], '/envelopes'],
            ['get_envelope_events', ['envelope' => $envelope], "/envelopes/{$envelope}/events"],
            ['list_templates', [], '/templates'],
            ['get_template', ['template' => $template], "/templates/{$template}"],
            ['list_contracts', [], '/contracts'],
            ['get_contract', ['contract' => $contract], "/contracts/{$contract}"],
            ['get_contract_history', ['contract' => $contract], "/contracts/{$contract}/history"],
        ];

        foreach ($cases as [$tool, $arguments, $path]) {
            $rest = $this->getJson('/api/v1'.$path, NativeApiScenario::headers($this->credential))->assertOk()->json();
            $result = $this->mcpCall($this->credential, $tool, $arguments);

            $this->assertFalse($result['isError'], $tool.': '.json_encode($result));
            $this->assertSame($rest, $result['structuredContent'], $tool);
            $this->assertSame($rest, json_decode($result['content'][0]['text'], true), $tool);
            $this->assertNotSame([], $rest['data'] ?? $rest, "{$tool} was compared against nothing.");
        }
    }

    public function test_whoami_is_me_and_says_agents_may_not_send(): void
    {
        $rest = $this->getJson('/api/v1/me', NativeApiScenario::headers($this->credential))->assertOk()->json();
        $result = $this->mcpCall($this->credential, 'whoami');

        $this->assertFalse($result['isError']);
        $limits = $result['structuredContent']['limits'] ?? null;
        unset($result['structuredContent']['limits']);
        $this->assertSame($rest + ['agents_may_send' => false, 'agents_may_request_send' => false], $result['structuredContent']);
        // The allowances this credential spends (ToolCallLimits), the whoami call itself counted.
        $this->assertSame('credential', $limits['applies_to'] ?? null);
        $this->assertSame(['limit' => 120, 'window_seconds' => 60, 'remaining' => 119], $limits['tool_calls'] ?? null);
    }

    public function test_get_envelope_is_the_envelope_with_its_values(): void
    {
        $envelope = $this->completed->public_id;
        $headers = NativeApiScenario::headers($this->credential);

        $rest = $this->getJson("/api/v1/envelopes/{$envelope}", $headers)->assertOk()->json();
        $values = $this->getJson("/api/v1/envelopes/{$envelope}/values", $headers)->assertOk()->json('data');
        $result = $this->mcpCall($this->credential, 'get_envelope', ['envelope' => $envelope]);

        $this->assertFalse($result['isError'], json_encode($result));
        $this->assertSame($rest + ['values' => $values], $result['structuredContent']);
        $this->assertNotSame([], $values);

        // Recipient delivery is on the REST resource, and so in the tool's result.
        $this->assertNotSame([], $rest['recipients']);
        foreach ($rest['recipients'] as $recipient) {
            $this->assertArrayHasKey('delivery', $recipient);
        }

        // The contract the envelope started, though it was sent against none.
        $this->assertSame([
            'contract_id' => $this->contract->public_id,
            'kind' => 'original',
            'restates' => false,
            'effective_date' => null,
            'instrument_id' => $this->contract->instruments()->sole()->public_id,
            'instrument_contract_id' => $this->contract->public_id,
        ], $result['structuredContent']['contract']);
    }

    public function test_download_links_fetch_the_recorded_bytes_without_a_credential(): void
    {
        $result = $this->mcpCall($this->credential, 'get_envelope_download_links', ['envelope' => $this->completed->public_id]);

        $this->assertFalse($result['isError'], json_encode($result));
        $links = $result['structuredContent']['links'];

        $published = Artifact::query()
            ->where('envelope_id', $this->completed->getKey())
            ->whereNotNull('published_at')
            ->get();

        $this->assertSame(
            [...$published->pluck('public_id')->sort()->values()->all(), null],
            [...collect($links)->pluck('artifact_id')->filter()->sort()->values()->all(), null],
        );
        $this->assertSame('evidence_bundle', end($links)['kind']);

        $pdf = collect($links)->firstWhere('kind', 'executed_pdf');
        $this->assertIsArray($pdf);

        // No credential: the link is the authority.
        $download = $this->get($pdf['url'])->assertOk();
        $this->assertSame($pdf['sha256'], $download->headers->get('X-Artifact-Sha256'));
        $this->assertSame($pdf['sha256'], hash('sha256', $download->streamedContent()));
    }

    public function test_download_links_of_an_unfinished_envelope_are_not_completed(): void
    {
        $sent = $this->scenario->sent();

        $error = $this->mcpToolError($this->mcpCall($this->credential, 'get_envelope_download_links', ['envelope' => $sent->public_id]));

        $this->assertSame('not_completed', $error['code']);
    }

    public function test_filters_reach_the_rest_route(): void
    {
        $sent = $this->scenario->sent();
        $headers = NativeApiScenario::headers($this->credential);

        $cases = [
            [['state' => ['completed']], 'state=completed', [$this->completed->public_id]],
            [['state' => ['sent', 'completed']], 'state=sent,completed', [$sent->public_id, $this->completed->public_id]],
            [['completed_from' => now()->subDay()->toDateString()], 'completed_from='.now()->subDay()->toDateString(), [$this->completed->public_id]],
            [['created_before' => '2000-01-01'], 'created_before=2000-01-01', []],
            [['limit' => 1], 'limit=1', null],
        ];

        foreach ($cases as [$arguments, $query, $expected]) {
            $rest = $this->getJson('/api/v1/envelopes?'.$query, $headers)->assertOk()->json();
            $result = $this->mcpCall($this->credential, 'list_envelopes', $arguments);

            $this->assertFalse($result['isError'], $query);
            $this->assertSame($rest, $result['structuredContent'], $query);

            if ($expected !== null) {
                $ids = array_column($rest['data'], 'id');
                sort($ids);
                sort($expected);
                $this->assertSame($expected, $ids, $query);
            }
        }
    }

    public function test_rest_refusals_come_back_as_tool_errors(): void
    {
        $headers = NativeApiScenario::headers($this->credential);

        $cases = [
            ['list_envelopes', ['created_from' => '2026-02-31'], '/envelopes?created_from=2026-02-31', 'validation_failed'],
            ['list_envelopes', ['cursor' => 'not-a-cursor'], '/envelopes?cursor=not-a-cursor', 'invalid_cursor'],
            ['get_envelope', ['envelope' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'], '/envelopes/01ARZ3NDEKTSV4RRFFQ69G5FAV', 'not_found'],
        ];

        foreach ($cases as [$tool, $arguments, $path, $code]) {
            $rest = $this->getJson('/api/v1'.$path, $headers)->json('error');
            $error = $this->mcpToolError($this->mcpCall($this->credential, $tool, $arguments));

            $this->assertSame($code, $error['code'], $tool);
            $this->assertSame($rest, $error, $tool);
        }
    }

    public function test_an_argument_outside_the_schema_is_a_protocol_error(): void
    {
        $cases = [
            ['get_envelope', ['envelope' => '../contracts']],
            ['get_envelope', []],
            ['list_envelopes', ['workspace' => 'another']],
            ['list_envelopes', ['state' => ['shredded']]],
            ['list_envelopes', ['limit' => 1000]],
        ];

        foreach ($cases as [$tool, $arguments]) {
            $this->mcp($this->credential, 'tools/call', ['name' => $tool, 'arguments' => $arguments === [] ? new stdClass : $arguments])
                ->assertOk()
                ->assertJsonPath('error.code', -32602);
        }
    }

    public function test_every_id_from_another_workspace_is_not_found(): void
    {
        $foreign = NativeApiScenario::create()->credential([Scope::McpUse, Scope::EnvelopesRead, Scope::TemplatesRead, Scope::ContractsRead]);
        $ids = [
            'envelope' => $this->completed->public_id,
            'template' => $this->template->template->public_id,
            'contract' => $this->contract->public_id,
        ];
        $checked = [];

        foreach (app(McpToolCatalog::class)->tools() as $name => $tool) {
            $parameters = $tool->rest()->pathParameters;

            // The write tools' tenancy is McpWriteToolsTest's.
            if ($parameters === [] || $tool->writes()) {
                continue;
            }

            $arguments = [];
            foreach ($parameters as $parameter) {
                $this->assertArrayHasKey($parameter, $ids, "No foreign id to try for {$name}'s `{$parameter}`.");
                $arguments[$parameter] = $ids[$parameter];
            }

            // The owner reaches it, so the refusal below is about the workspace and nothing else.
            $this->assertFalse($this->mcpCall($this->credential, $name, $arguments)['isError'] ?? true, $name);

            $error = $this->mcpToolError($this->mcpCall($foreign, $name, $arguments));
            $this->assertSame('not_found', $error['code'], $name);
            $this->assertStringNotContainsString($this->scenario->workspace->name, json_encode($error, JSON_THROW_ON_ERROR), $name);

            $checked[] = $name;
        }

        $this->assertSame(['get_envelope', 'get_envelope_events', 'get_envelope_download_links', 'get_template', 'get_contract', 'get_contract_history'], $checked);

        // And the lists, which take no id, show the other workspace nothing of this one.
        foreach (['list_envelopes', 'list_templates', 'list_contracts'] as $list) {
            $this->assertSame([], $this->mcpCall($foreign, $list)['structuredContent']['data'], $list);
        }
    }
}

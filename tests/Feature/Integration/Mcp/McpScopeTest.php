<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Mcp;

use App\Domain\Identity\Credentials\Scope;
use App\Domain\Integration\Mcp\McpToolCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use stdClass;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * A credential sees the tools its scopes allow, and no others; a tool it cannot see answers a
 * direct call the way its REST route would.
 */
class McpScopeTest extends TestCase
{
    use InteractsWithMcp;
    use RefreshDatabase;

    private const ENVELOPE_TOOLS = ['list_envelopes', 'get_envelope', 'get_envelope_events', 'get_envelope_download_links'];

    private const TEMPLATE_TOOLS = ['list_templates', 'get_template'];

    private const CONTRACT_TOOLS = ['list_contracts', 'get_contract', 'get_contract_history'];

    /** send_envelope is offered with the scope: a connection that may not send asks with it (issue #252). */
    private const DRAFT_TOOLS = ['create_draft_from_template', 'update_draft', 'send_envelope'];

    private const SEND_TOOLS = ['cancel_envelope', 'resend_invitation'];

    private const CONTRACT_WRITE_TOOLS = ['set_contract_terms', 'record_contract_notice', 'request_upload_url', 'import_agreement'];

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scenario = NativeApiScenario::create();
    }

    public function test_mcp_use_alone_sees_only_whoami(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse]);

        $this->assertSame(['whoami'], $this->mcpToolNames($credential));
        $this->assertStringContainsString(
            'Tools available to this connection: whoami.',
            (string) $this->mcpInitialize($credential)->json('result.instructions'),
        );
    }

    public function test_each_read_scope_adds_exactly_its_own_tools(): void
    {
        $cases = [
            [[Scope::EnvelopesRead], self::ENVELOPE_TOOLS],
            [[Scope::TemplatesRead], self::TEMPLATE_TOOLS],
            [[Scope::ContractsRead], self::CONTRACT_TOOLS],
            [[Scope::EnvelopesRead, Scope::ContractsRead], [...self::ENVELOPE_TOOLS, ...self::CONTRACT_TOOLS]],
            [[Scope::EnvelopesRead, Scope::TemplatesRead, Scope::ContractsRead], [...self::ENVELOPE_TOOLS, ...self::TEMPLATE_TOOLS, ...self::CONTRACT_TOOLS]],
        ];

        foreach ($cases as [$scopes, $tools]) {
            $credential = $this->scenario->credential([Scope::McpUse, ...$scopes]);

            $this->assertSame(['whoami', ...$tools], $this->mcpToolNames($credential), implode(', ', array_map(
                static fn (Scope $scope): string => $scope->value,
                $scopes,
            )));
        }
    }

    public function test_write_scopes_grant_their_write_tools_and_no_read_tool(): void
    {
        // Nothing is implied: `envelopes:write` does not grant `envelopes:read` on REST, so it
        // does not grant the read tools here. The send tools wait for the workspace setting.
        $credential = $this->scenario->credential([
            Scope::McpUse,
            Scope::EnvelopesWrite,
            Scope::TemplatesWrite,
            Scope::ContractsWrite,
            Scope::WebhooksManage,
        ]);

        $this->assertSame(['whoami', ...self::DRAFT_TOOLS, ...self::CONTRACT_WRITE_TOOLS], $this->mcpToolNames($credential));
    }

    public function test_each_write_scope_adds_exactly_its_own_tools(): void
    {
        $cases = [
            [[Scope::EnvelopesWrite], false, self::DRAFT_TOOLS],
            [[Scope::EnvelopesWrite], true, [...self::DRAFT_TOOLS, ...self::SEND_TOOLS]],
            [[Scope::ContractsWrite], false, self::CONTRACT_WRITE_TOOLS],
            // The credential's "may send" adds nothing it has no scope for.
            [[Scope::ContractsWrite], true, self::CONTRACT_WRITE_TOOLS],
            [[Scope::TemplatesWrite], true, []],
        ];

        foreach ($cases as [$scopes, $maySend, $tools]) {
            $credential = $this->scenario->credential([Scope::McpUse, ...$scopes]);
            $credential->credential->forceFill(['mcp_may_send' => $maySend])->save();

            $this->assertSame(['whoami', ...$tools], $this->mcpToolNames($credential), implode(', ', array_map(
                static fn (Scope $scope): string => $scope->value,
                $scopes,
            )).($maySend ? ', may send' : ''));
        }
    }

    public function test_a_withheld_tool_called_by_name_is_refused_with_the_scope_it_needs(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse]);
        $catalog = app(McpToolCatalog::class);

        foreach ($catalog->tools() as $name => $tool) {
            $scope = $tool->operation->requirement->scopes[0];

            if ($scope === McpToolCatalog::CONNECTION_SCOPE) {
                continue;
            }

            // Arguments that would be valid, so the refusal cannot be a schema failure.
            $arguments = [];
            foreach ($tool->rest()->pathParameters as $parameter) {
                $arguments[$parameter] = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
            }

            $error = $this->mcpToolError($this->mcpCall($credential, $name, $arguments));

            $this->assertSame([
                'code' => 'insufficient_scope',
                'message' => "This API credential is not granted '{$scope}'.",
                'details' => ['required_scope' => $scope],
            ], $error, $name);
        }
    }

    public function test_the_refusal_is_the_rest_routes_refusal(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse]);

        $rest = $this->getJson('/api/v1/contracts', NativeApiScenario::headers($credential))
            ->assertForbidden()
            ->json('error');

        $this->assertSame($rest, $this->mcpToolError($this->mcpCall($credential, 'list_contracts')));
    }

    public function test_a_name_that_is_no_tool_is_a_protocol_error(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse]);

        $this->mcp($credential, 'tools/call', ['name' => 'sign_envelope', 'arguments' => new stdClass])
            ->assertOk()
            ->assertJsonPath('error.code', -32602);
    }
}

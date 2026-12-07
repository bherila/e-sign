<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Mcp;

use App\Domain\Identity\Credentials\Scope;
use App\Domain\Integration\Mcp\McpServerFactory;
use App\Domain\Integration\Mcp\McpToolCatalog;
use App\Http\Middleware\Api\McpRequestSizeLimit;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * `/api/v1/mcp` as a client meets it: the round trip, the doors in front of it, and the kill
 * switch.
 */
class McpEndpointTest extends TestCase
{
    use InteractsWithMcp;
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scenario = NativeApiScenario::create();
    }

    public function test_initialize_then_list_then_call(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead]);

        $initialize = $this->mcpInitialize($credential)->assertOk();

        $this->assertSame(self::MCP_PROTOCOL, $initialize->json('result.protocolVersion'));
        $this->assertSame(McpServerFactory::NAME, $initialize->json('result.serverInfo.name'));
        $this->assertSame(McpServerFactory::TITLE, $initialize->json('result.serverInfo.title'));
        $this->assertSame(app(McpToolCatalog::class)->version(), $initialize->json('result.serverInfo.version'));
        $this->assertMatchesRegularExpression('/^1\.0\.0\+[0-9a-f]{12}$/', $initialize->json('result.serverInfo.version'));
        $this->assertSame(['tools' => []], $initialize->json('result.capabilities'));
        $this->assertStringContainsString(
            'Tools available to this connection: whoami, list_envelopes, get_envelope, get_envelope_events, get_envelope_download_links.',
            (string) $initialize->json('result.instructions'),
        );

        // Stateless: no session to carry, so the next request stands on its own.
        $this->assertFalse($initialize->headers->has('Mcp-Session-Id'));

        $this->assertSame(
            ['whoami', 'list_envelopes', 'get_envelope', 'get_envelope_events', 'get_envelope_download_links'],
            $this->mcpToolNames($credential),
        );

        $result = $this->mcpCall($credential, 'whoami');

        $this->assertFalse($result['isError']);
        $this->assertSame($this->scenario->workspace->public_id, $result['structuredContent']['workspace']['id']);
        $this->assertSame(['envelopes:read', 'mcp:use'], $result['structuredContent']['scopes']);
        $this->assertFalse($result['structuredContent']['agents_may_send']);
        $this->assertSame($result['structuredContent'], json_decode($result['content'][0]['text'], true));
    }

    /**
     * The REST API takes a service credential as `Authorization: <secret>` as well as
     * `Authorization: Bearer <secret>`, so the endpoint must too: the session namespace comes from
     * the credential that authenticated, not from how the header spelled it.
     */
    public function test_the_raw_authorization_form_works_through_initialize_list_and_call(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead]);

        foreach ([$credential->secret, 'Bearer '.$credential->secret] as $authorization) {
            $this->mcpInitialize($authorization)->assertOk();

            $this->assertSame(
                ['whoami', 'list_envelopes', 'get_envelope', 'get_envelope_events', 'get_envelope_download_links'],
                $this->mcpToolNames($authorization),
            );

            $result = $this->mcpCall($authorization, 'whoami');

            $this->assertFalse($result['isError']);
            $this->assertSame($this->scenario->workspace->public_id, $result['structuredContent']['workspace']['id']);
        }
    }

    public function test_a_notification_is_accepted_without_a_body(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse]);

        $this->postJson(self::MCP_PATH, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], [
            'Authorization' => 'Bearer '.$credential->secret,
            'Accept' => 'application/json, text/event-stream',
            'Mcp-Protocol-Version' => self::MCP_PROTOCOL,
        ])->assertStatus(202);
    }

    public function test_a_credential_without_mcp_use_is_refused_and_keeps_its_rest_access(): void
    {
        $credential = $this->scenario->credential([Scope::EnvelopesRead, Scope::TemplatesRead]);

        $this->mcp($credential, 'tools/list')
            ->assertForbidden()
            ->assertExactJson(['error' => [
                'code' => 'insufficient_scope',
                'message' => "This API credential is not granted 'mcp:use'.",
                'details' => ['required_scope' => 'mcp:use'],
            ]]);

        $this->getJson('/api/v1/envelopes', NativeApiScenario::headers($credential))->assertOk();
        $this->getJson('/api/v1/templates', NativeApiScenario::headers($credential))->assertOk();
    }

    public function test_no_credential_is_refused_like_the_rest_api(): void
    {
        $this->mcp(null, 'tools/list')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_credential');

        $this->mcp('Bearer esk_notakey_notasecret', 'tools/list')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_credential');
    }

    public function test_a_revoked_credential_is_refused(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead]);
        $credential->credential->forceFill(['revoked_at' => now()])->save();

        $this->mcp($credential, 'tools/list')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_credential');
    }

    public function test_the_kill_switch_hides_the_endpoint_and_leaves_rest_alone(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead]);
        config(['esign.mcp.enabled' => false]);

        $this->mcpInitialize($credential)
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');

        // Checked before authentication, so a switched-off endpoint says nothing about the
        // credential either.
        $this->mcp(null, 'tools/list')->assertNotFound();
        $this->call('OPTIONS', self::MCP_PATH)->assertNotFound();

        $this->getJson('/api/v1/envelopes', NativeApiScenario::headers($credential))->assertOk();

        config(['esign.mcp.enabled' => true]);

        $this->mcpInitialize($credential)->assertOk();
    }

    public function test_a_browser_origin_must_be_allow_listed(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse]);

        $this->mcp($credential, 'tools/list', headers: ['Origin' => 'https://elsewhere.example'])
            ->assertForbidden();

        config(['esign.mcp.allowed_origins' => ['https://agent.example']]);

        $this->mcp($credential, 'tools/list', headers: ['Origin' => 'https://agent.example'])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', 'https://agent.example');

        $this->mcp($credential, 'tools/list', headers: ['Origin' => 'https://elsewhere.example'])
            ->assertForbidden();
    }

    public function test_the_preflight_answers_only_an_allow_listed_origin(): void
    {
        config(['esign.mcp.allowed_origins' => ['https://agent.example']]);

        $allowed = $this->call('OPTIONS', self::MCP_PATH, server: [
            'HTTP_ORIGIN' => 'https://agent.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);

        $allowed->assertNoContent();
        $allowed->assertHeader('Access-Control-Allow-Origin', 'https://agent.example');

        $refused = $this->call('OPTIONS', self::MCP_PATH, server: [
            'HTTP_ORIGIN' => 'https://elsewhere.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);

        $refused->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_a_host_other_than_the_application_is_refused(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse]);

        $this->postJson('http://attacker.example'.self::MCP_PATH, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ], NativeApiScenario::headers($credential, ['Accept' => 'application/json, text/event-stream']))
            ->assertForbidden()
            ->assertJsonPath('message', 'Invalid MCP service host.');
    }

    public function test_with_a_port_in_app_url_the_same_host_is_accepted_with_or_without_it(): void
    {
        // The production image's nginx passes PHP the Host without its port (Debian's
        // fastcgi_params), so a deployment on a non-default port must still be reachable. The
        // host name itself is still matched exactly.
        config(['app.url' => 'https://esign.example.test:8443']);
        $credential = $this->scenario->credential([Scope::McpUse]);
        $call = fn (string $origin) => $this->postJson($origin.self::MCP_PATH, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
        ], NativeApiScenario::headers($credential, ['Accept' => 'application/json, text/event-stream']));

        $call('https://esign.example.test:8443')->assertOk();
        $call('https://esign.example.test')->assertOk();
        $call('https://esign.example.test:9443')->assertForbidden()->assertJsonPath('message', 'Invalid MCP service host.');
        $call('https://attacker.example:8443')->assertForbidden()->assertJsonPath('message', 'Invalid MCP service host.');
    }

    public function test_there_is_no_stream_and_no_session_to_end(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse]);
        $headers = NativeApiScenario::headers($credential, ['Accept' => 'application/json, text/event-stream']);

        $this->get(self::MCP_PATH, $headers)->assertStatus(405);
        $this->delete(self::MCP_PATH, [], $headers)->assertStatus(405);
    }

    public function test_a_batch_is_refused(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse]);

        $this->postJson(self::MCP_PATH, [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
        ], NativeApiScenario::headers($credential, ['Accept' => 'application/json, text/event-stream']))
            ->assertStatus(400)
            ->assertJsonPath('error.code', -32600);
    }

    public function test_responses_are_never_cached(): void
    {
        $credential = $this->scenario->credential([Scope::McpUse]);

        $response = $this->mcp($credential, 'tools/list')->assertOk();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    public function test_an_oversized_body_is_refused_before_anything_decodes_it(): void
    {
        config(['esign.mcp.max_request_bytes' => 1024]);
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['pad' => str_repeat('a', 2048)]]);

        // No credential at all: the ceiling answers before authentication, the Host and Origin
        // checks, and the framework's global middleware that would decode the JSON.
        foreach ([['CONTENT_LENGTH' => (string) strlen($body)], []] as $declared) {
            $response = $this->call('POST', self::MCP_PATH, [], [], [], $declared + [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json, text/event-stream',
            ], $body);

            $response->assertStatus(413)->assertExactJson(['message' => 'MCP request exceeds the configured limit.']);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }

        // Ahead of the defaults that read and walk a JSON body.
        $global = app(Kernel::class)->getGlobalMiddleware();
        $this->assertLessThan(array_search(TrimStrings::class, $global, true), array_search(McpRequestSizeLimit::class, $global, true));
        $this->assertLessThan(array_search(ConvertEmptyStringsToNull::class, $global, true), array_search(McpRequestSizeLimit::class, $global, true));
    }

    public function test_the_ceiling_leaves_a_switched_off_endpoint_and_other_routes_alone(): void
    {
        config(['esign.mcp.max_request_bytes' => 16]);
        $credential = $this->scenario->credential([Scope::McpUse]);

        config(['esign.mcp.enabled' => false]);
        $this->postJson(self::MCP_PATH, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], NativeApiScenario::headers($credential))
            ->assertNotFound();

        config(['esign.mcp.enabled' => true]);
        $this->getJson('/api/v1/me', NativeApiScenario::headers($credential))->assertOk();
    }
}

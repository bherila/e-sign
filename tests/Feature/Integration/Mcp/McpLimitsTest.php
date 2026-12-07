<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Mcp;

use App\Domain\Identity\Agents\AgentSendSetting;
use App\Domain\Identity\Credentials\IssuedServiceCredential;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use stdClass;
use Tests\Support\InteractsWithAgentOAuth;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * The MCP endpoint's limits (docs/api/mcp-v1.md, "Limits"): every `tools/call` spends a per-minute
 * allowance, the tools that email people also spend a stricter hourly one, each counted per
 * service credential or per person, and a call over either is refused as a tool error carrying
 * the REST API's 429 body, with `Retry-After` on the response.
 */
final class McpLimitsTest extends TestCase
{
    use InteractsWithAgentOAuth;
    use InteractsWithMcp;
    use RefreshDatabase;

    protected array $envOverrides = ['OAUTH_SERVER_ENABLED' => 'true'];

    private const BOGUS_ENVELOPE = '01J0000000000000000000000A';

    private const BOGUS_RECIPIENT = '01J0000000000000000000000B';

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
        config(['esign.mcp.limits.tool_calls_per_minute' => 5, 'esign.mcp.limits.send_calls_per_hour' => 2]);
    }

    public function test_the_defaults_are_documented_and_whoami_reports_them(): void
    {
        config([
            'esign.mcp.limits.tool_calls_per_minute' => (int) env('ESIGN_MCP_TOOL_CALLS_PER_MINUTE', 120),
            'esign.mcp.limits.send_calls_per_hour' => (int) env('ESIGN_MCP_SEND_CALLS_PER_HOUR', 30),
        ]);
        $credential = $this->credential();

        $limits = $this->mcpCall($credential, 'whoami')['structuredContent']['limits'];

        $this->assertSame([
            'applies_to' => 'credential',
            'tool_calls' => ['limit' => 120, 'window_seconds' => 60, 'remaining' => 119],
            'send_tool_calls' => [
                'limit' => 30,
                'window_seconds' => 3600,
                'remaining' => 30,
                'tools' => ['send_envelope', 'cancel_envelope', 'resend_invitation'],
            ],
        ], $limits);
    }

    public function test_a_call_over_the_limit_is_a_tool_error_shaped_like_the_rest_429_and_is_not_counted(): void
    {
        $credential = $this->credential();

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->mcpCall($credential, 'whoami')['isError']);
        }

        $response = $this->call6th($credential);
        $error = $this->mcpToolError((array) $response->json('result'));

        $this->assertSame('too_many_requests', $error['code']);
        $this->assertSame('tool_call_limit', $error['details']['reason']);
        $this->assertSame(5, $error['details']['limit']);
        $this->assertSame(60, $error['details']['window_seconds']);
        $this->assertSame(60, $error['details']['retry_after_seconds']);
        $this->assertStringContainsString('Try again in 60 seconds', $error['message']);
        $this->assertSame('60', $response->headers->get('Retry-After'));

        // Neither listing nor initializing spends anything, and nothing is held against a caller
        // that waits: the refused calls were not counted.
        $this->mcpInitialize($credential)->assertOk()->assertHeaderMissing('Retry-After');
        $this->mcpToolNames($credential);
        $this->travel(61)->seconds();
        $this->assertFalse($this->mcpCall($credential, 'whoami')['isError']);
        $this->assertSame(3, $this->mcpCall($credential, 'whoami')['structuredContent']['limits']['tool_calls']['remaining']);
    }

    public function test_the_tools_that_email_people_have_a_stricter_allowance_of_their_own(): void
    {
        $credential = $this->credential();

        $this->assertNotTooMany($this->resend($credential));
        $this->assertNotTooMany($this->cancel($credential));

        $refused = $this->mcp($credential, 'tools/call', ['name' => 'resend_invitation', 'arguments' => $this->resendArguments()]);
        $error = $this->mcpToolError((array) $refused->json('result'));
        $this->assertSame('send_tool_call_limit', $error['details']['reason']);
        $this->assertSame(2, $error['details']['limit']);
        $this->assertSame(3600, $error['details']['window_seconds']);
        $this->assertSame('3600', $refused->headers->get('Retry-After'));

        // A refused send spent nothing of the general allowance either: 5 - 2 sends - this one.
        $limits = $this->mcpCall($credential, 'whoami')['structuredContent']['limits'];
        $this->assertSame(2, $limits['tool_calls']['remaining']);
        $this->assertSame(0, $limits['send_tool_calls']['remaining']);

        // Reads carry on while sends wait out the hour.
        $this->assertFalse($this->mcpCall($credential, 'list_envelopes')['isError']);

        $this->travel(61)->minutes();
        $this->assertNotTooMany($this->resend($credential));
    }

    public function test_each_credential_has_its_own_allowance(): void
    {
        $first = $this->credential();
        $second = $this->credential();

        for ($i = 0; $i < 5; $i++) {
            $this->mcpCall($first, 'whoami');
        }

        $this->mcpToolError((array) $this->call6th($first)->json('result'));
        $this->assertFalse($this->mcpCall($second, 'whoami')['isError']);
    }

    public function test_a_person_has_one_allowance_across_their_connections_apart_from_any_credential(): void
    {
        $this->useAgentOAuthKeys();
        $person = User::factory()->create();
        $this->member($this->scenario->workspace, $person, WorkspaceRole::Owner);
        $credential = $this->credential();
        $one = 'Bearer '.$this->connectAgent($person, $this->scenario->workspace, 'mcp:use envelopes:read')['access_token'];
        $two = 'Bearer '.$this->connectAgent($person, $this->scenario->workspace, 'mcp:use envelopes:read')['access_token'];

        $whoami = $this->mcpCall($one, 'whoami')['structuredContent']['limits'];
        $this->assertSame('person', $whoami['applies_to']);
        $this->assertSame(4, $whoami['tool_calls']['remaining']);

        // The credential's calls are not the person's.
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->mcpCall($credential, 'whoami')['isError']);
        }
        $this->mcpToolError((array) $this->call6th($credential)->json('result'));
        $this->app['auth']->forgetGuards();

        // Two clients of one person share theirs: 1 + 2 + 2 is the five.
        for ($i = 0; $i < 2; $i++) {
            $this->assertFalse($this->mcpCall($one, 'whoami')['isError']);
            $this->app['auth']->forgetGuards();
            $this->assertFalse($this->mcpCall($two, 'whoami')['isError']);
            $this->app['auth']->forgetGuards();
        }

        $error = $this->mcpToolError((array) $this->call6th($two)->json('result'));
        $this->assertStringStartsWith('Your agents have made 5 tool calls', $error['message']);

        // Another person in the workspace is not held back by this one.
        $colleague = User::factory()->create();
        $this->member($this->scenario->workspace, $colleague, WorkspaceRole::Sender);
        $theirs = 'Bearer '.$this->connectAgent($colleague, $this->scenario->workspace, 'mcp:use envelopes:read')['access_token'];
        $this->assertFalse($this->mcpCall($theirs, 'whoami')['isError']);
    }

    public function test_zero_switches_a_limit_off(): void
    {
        config(['esign.mcp.limits.tool_calls_per_minute' => 0, 'esign.mcp.limits.send_calls_per_hour' => 0]);
        $credential = $this->credential();

        for ($i = 0; $i < 8; $i++) {
            $this->assertFalse($this->mcpCall($credential, 'whoami')['isError']);
            $this->assertNotTooMany($this->resend($credential));
        }

        $limits = $this->mcpCall($credential, 'whoami')['structuredContent']['limits'];
        $this->assertSame(['limit' => null, 'window_seconds' => 60, 'remaining' => null], $limits['tool_calls']);
        $this->assertNull($limits['send_tool_calls']['limit']);
    }

    private function credential(): IssuedServiceCredential
    {
        app(AgentSendSetting::class)->change($this->scenario->workspace, $this->scenario->signing->user, true);

        return $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead, Scope::EnvelopesWrite]);
    }

    private function call6th(IssuedServiceCredential|string $credential): TestResponse
    {
        return $this->mcp($credential, 'tools/call', ['name' => 'whoami', 'arguments' => new stdClass])->assertOk();
    }

    /** @return array<string, mixed> */
    private function resend(IssuedServiceCredential $credential): array
    {
        return $this->mcpCall($credential, 'resend_invitation', $this->resendArguments());
    }

    /** @return array<string, mixed> */
    private function cancel(IssuedServiceCredential $credential): array
    {
        return $this->mcpCall($credential, 'cancel_envelope', [
            'envelope' => self::BOGUS_ENVELOPE,
            'reason' => 'Synthetic withdrawal',
            'idempotency_key' => 'limits-cancel',
        ]);
    }

    /** @return array<string, string> */
    private function resendArguments(): array
    {
        return ['envelope' => self::BOGUS_ENVELOPE, 'recipient' => self::BOGUS_RECIPIENT];
    }

    /**
     * The call ran (here, to a 404 on an envelope that does not exist): it was not refused.
     *
     * @param  array<string, mixed>  $result
     */
    private function assertNotTooMany(array $result): void
    {
        $this->assertSame('not_found', $this->mcpToolError($result)['code']);
    }
}

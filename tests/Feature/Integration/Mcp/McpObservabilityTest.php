<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Mcp;

use App\Domain\Identity\Credentials\IssuedServiceCredential;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Integration\Mcp\ObservedToolHandler;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Tests\Support\InteractsWithAgentOAuth;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * One log line per `tools/call` (docs/api/mcp-v1.md, "Observability"): tool, outcome, error code,
 * duration, caller kind and workspace, and never the call's arguments, its result, or anyone's
 * name or email address.
 */
final class McpObservabilityTest extends TestCase
{
    use InteractsWithAgentOAuth;
    use InteractsWithMcp;
    use RefreshDatabase;

    protected array $envOverrides = ['OAUTH_SERVER_ENABLED' => 'true'];

    /** Put into every argument below; must never reach a log. */
    private const SENTINEL = 'zq-sentinel-7f3a';

    private NativeApiScenario $scenario;

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->scenario = NativeApiScenario::create();
        Log::listen(function (MessageLogged $message): void {
            $this->logged[] = $message;
        });
    }

    public function test_a_call_is_logged_with_identifiers_only_and_its_arguments_never_reach_the_log(): void
    {
        $credential = $this->credential();
        $version = $this->scenario->publishedTemplateVersion();

        $draft = $this->mcpCall($credential, 'create_draft_from_template', [
            'template_version_id' => $version->public_id,
            'title' => 'Draft '.self::SENTINEL,
            'recipients' => [
                ['id' => 'buyer', 'name' => 'Buyer '.self::SENTINEL, 'email' => self::SENTINEL.'@buyer.test'],
                ['id' => 'seller', 'name' => 'Seller '.self::SENTINEL, 'email' => self::SENTINEL.'@seller.test'],
            ],
            'idempotency_key' => self::SENTINEL,
        ]);
        $this->assertFalse($draft['isError'], json_encode($draft));
        // The result carries the sentinel back; the log must not.
        $this->assertStringContainsString(self::SENTINEL, json_encode($draft, JSON_THROW_ON_ERROR));

        $line = $this->onlyToolLine();
        $this->assertSame('info', $line->level);
        $this->assertSame([
            'tool' => 'create_draft_from_template',
            'outcome' => 'ok',
            'error_code' => null,
            'caller_kind' => 'service_credential',
            'workspace_id' => (int) $this->scenario->workspace->getKey(),
            'credential_prefix' => $credential->credential->prefix,
        ], array_diff_key($line->context, ['duration_ms' => true]));
        $this->assertIsFloat($line->context['duration_ms']);
        $this->assertGreaterThanOrEqual(0.0, $line->context['duration_ms']);

        $this->assertNothingLoggedContains(self::SENTINEL);
    }

    public function test_each_outcome_is_named_and_a_tool_name_the_catalog_does_not_know_is_not_repeated(): void
    {
        $credential = $this->credential();

        // A tool error: the REST error's code, never its message (which may quote the input).
        $this->mcpCall($credential, 'get_envelope', ['envelope' => '01J0000000000000000000000A']);
        // Arguments that do not match the schema.
        $this->mcp($credential, 'tools/call', ['name' => 'get_envelope', 'arguments' => ['envelope' => self::SENTINEL, 'extra' => self::SENTINEL]])->assertOk();
        // A name a client made up.
        $this->mcp($credential, 'tools/call', ['name' => 'drop_'.self::SENTINEL, 'arguments' => ['x' => self::SENTINEL]])->assertOk();

        $lines = $this->toolLines();
        $this->assertCount(3, $lines);

        $this->assertSame('get_envelope', $lines[0]->context['tool']);
        $this->assertSame('tool_error', $lines[0]->context['outcome']);
        $this->assertSame('not_found', $lines[0]->context['error_code']);

        $this->assertSame('get_envelope', $lines[1]->context['tool']);
        $this->assertContains($lines[1]->context['outcome'], ['protocol_error', 'tool_error']);
        $this->assertNotNull($lines[1]->context['error_code']);

        $this->assertSame('(unknown)', $lines[2]->context['tool']);
        $this->assertContains($lines[2]->context['outcome'], ['protocol_error', 'tool_error']);

        $this->assertNothingLoggedContains(self::SENTINEL);
    }

    public function test_a_call_refused_for_a_limit_is_logged_as_that(): void
    {
        config(['esign.mcp.limits.tool_calls_per_minute' => 1]);
        $credential = $this->credential();

        $this->mcpCall($credential, 'whoami');
        $this->mcpCall($credential, 'whoami');

        $lines = $this->toolLines();
        $this->assertSame(['ok', 'tool_error'], array_map(static fn (MessageLogged $line): string => $line->context['outcome'], $lines));
        $this->assertSame('too_many_requests', $lines[1]->context['error_code']);
    }

    public function test_an_oauth_caller_is_named_by_its_client_never_by_its_person(): void
    {
        $this->useAgentOAuthKeys();
        $person = User::factory()->create(['name' => 'Person '.self::SENTINEL, 'email' => self::SENTINEL.'@person.test']);
        $this->member($this->scenario->workspace, $person, WorkspaceRole::Owner);
        $tokens = $this->connectAgent($person, $this->scenario->workspace, 'mcp:use envelopes:read');
        $this->logged = [];

        $whoami = $this->mcpCall('Bearer '.$tokens['access_token'], 'whoami');
        $this->assertFalse($whoami['isError']);

        $line = $this->onlyToolLine();
        $this->assertSame('oauth', $line->context['caller_kind']);
        $this->assertSame($tokens['client_id'], $line->context['oauth_client_id']);
        $this->assertSame((int) $this->scenario->workspace->getKey(), $line->context['workspace_id']);
        $this->assertArrayNotHasKey('credential_prefix', $line->context);

        $this->assertNothingLoggedContains(self::SENTINEL);
        $this->assertNothingLoggedContains((string) $person->email);
    }

    private function credential(): IssuedServiceCredential
    {
        return $this->scenario->credential([Scope::McpUse, Scope::EnvelopesRead, Scope::EnvelopesWrite, Scope::TemplatesRead]);
    }

    /** @return list<MessageLogged> */
    private function toolLines(): array
    {
        return array_values(array_filter(
            $this->logged,
            static fn (MessageLogged $message): bool => $message->message === ObservedToolHandler::MESSAGE,
        ));
    }

    private function onlyToolLine(): MessageLogged
    {
        $lines = $this->toolLines();
        $this->assertCount(1, $lines);

        return $lines[0];
    }

    /** Every line logged during the test, its message and its whole context. */
    private function assertNothingLoggedContains(string $needle): void
    {
        $this->assertNotEmpty($this->logged);

        foreach ($this->logged as $message) {
            $this->assertStringNotContainsString($needle, $message->message);
            $this->assertStringNotContainsString($needle, (string) json_encode($message->context, JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
    }
}

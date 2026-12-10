<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Mcp;

use App\Domain\Identity\Credentials\IssuedServiceCredential;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\OAuth\AgentConnection;
use App\Domain\Identity\OAuth\LogPseudonym;
use App\Domain\Integration\Mcp\ObservedToolHandler;
use App\Http\Middleware\Api\LogAgentRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use stdClass;
use Tests\Support\InteractsWithAgentOAuth;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * One log line per `tools/call` (docs/api/mcp-v1.md, "Observability"): tool, outcome, error code,
 * duration, request id, idempotency outcome, caller kind and workspace, and for an OAuth caller
 * the client, an opaque person reference, the connection and an opaque token reference; never the
 * call's arguments (the idempotency key among them), its result, the token, or anyone's name or
 * email address.
 */
final class McpObservabilityTest extends TestCase
{
    use InteractsWithAgentOAuth;
    use InteractsWithMcp;
    use RefreshDatabase;

    /** Put into every argument below; must never reach a log. */
    private const SENTINEL = 'zq-sentinel-7f3a';

    private NativeApiScenario $scenario;

    /** The template version every draft below is made from, so a retry is the same request. */
    private ?string $templateVersion = null;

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

        $response = $this->createDraft($credential, self::SENTINEL);
        $draft = (array) $response->json('result');
        $this->assertFalse($draft['isError'], json_encode($draft));
        // The result carries the sentinel back; the log must not.
        $this->assertStringContainsString(self::SENTINEL, json_encode($draft, JSON_THROW_ON_ERROR));

        $line = $this->onlyToolLine();
        $this->assertSame('info', $line->level);
        $this->assertSame([
            'tool' => 'create_draft_from_template',
            'outcome' => 'ok',
            'error_code' => null,
            'request_id' => $response->headers->get('X-Request-Id'),
            'idempotency' => 'first',
            'caller_kind' => 'service_credential',
            'workspace_id' => (int) $this->scenario->workspace->getKey(),
            'credential_prefix' => $credential->credential->prefix,
        ], array_diff_key($line->context, ['duration_ms' => true]));
        $this->assertIsFloat($line->context['duration_ms']);
        $this->assertGreaterThanOrEqual(0.0, $line->context['duration_ms']);

        $this->assertNothingLoggedContains(self::SENTINEL);
    }

    public function test_each_call_names_the_request_it_was_answered_in(): void
    {
        $credential = $this->credential();

        $first = $this->mcp($credential, 'tools/call', ['name' => 'whoami', 'arguments' => new stdClass])->assertOk();
        $second = $this->mcp($credential, 'tools/call', ['name' => 'whoami', 'arguments' => new stdClass])->assertOk();

        $lines = $this->toolLines();
        $this->assertCount(2, $lines);
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/D', (string) $first->headers->get('X-Request-Id'));
        $this->assertSame($first->headers->get('X-Request-Id'), $lines[0]->context['request_id']);
        $this->assertSame($second->headers->get('X-Request-Id'), $lines[1]->context['request_id']);
        $this->assertNotSame($lines[0]->context['request_id'], $lines[1]->context['request_id']);
        // A read never reaches the idempotency layer.
        $this->assertArrayHasKey('idempotency', $lines[0]->context);
        $this->assertNull($lines[0]->context['idempotency']);
    }

    /**
     * Refusals answered before any route middleware runs carry the header as well: the size
     * ceiling (a global middleware) and a method no route takes (the router's 405). Pages
     * outside the API are left alone.
     */
    public function test_a_refusal_answered_before_routing_still_names_its_request(): void
    {
        config(['esign.mcp.max_request_bytes' => 1024]);
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['pad' => str_repeat('a', 2048)]]);

        $oversized = $this->call('POST', self::MCP_PATH, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
        ], $body)->assertStatus(413);
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/D', (string) $oversized->headers->get('X-Request-Id'));

        $unsupported = $this->call('PUT', self::MCP_PATH)->assertStatus(405);
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/D', (string) $unsupported->headers->get('X-Request-Id'));

        $restUnsupported = $this->call('PATCH', '/api/v1/envelopes')->assertStatus(405);
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/D', (string) $restUnsupported->headers->get('X-Request-Id'));

        $this->assertFalse($this->get('/up')->headers->has('X-Request-Id'));
    }

    public function test_a_request_id_the_client_sends_is_not_taken(): void
    {
        $response = $this->mcp($this->credential(), 'tools/call', ['name' => 'whoami', 'arguments' => new stdClass], [
            'X-Request-Id' => self::SENTINEL.'@person.test',
        ])->assertOk();

        $this->assertNotSame(self::SENTINEL.'@person.test', $response->headers->get('X-Request-Id'));
        $this->assertSame($response->headers->get('X-Request-Id'), $this->onlyToolLine()->context['request_id']);
        $this->assertNothingLoggedContains(self::SENTINEL);
    }

    public function test_a_write_reports_what_the_idempotency_layer_did_and_never_the_key(): void
    {
        $credential = $this->credential();

        $this->createDraft($credential, self::SENTINEL);
        $this->createDraft($credential, self::SENTINEL);
        $this->createDraft($credential, self::SENTINEL, title: 'Another draft');
        $this->createDraft($credential, null);

        $this->assertSame(
            ['first', 'replayed', 'refused', 'none'],
            array_map(static fn (MessageLogged $line): ?string => $line->context['idempotency'], $this->toolLines()),
        );
        $this->assertSame('idempotency_key_reused', $this->toolLines()[2]->context['error_code']);
        $this->assertNothingLoggedContains(self::SENTINEL);
    }

    public function test_a_write_refused_before_the_idempotency_layer_reports_no_outcome(): void
    {
        // A credential that may not write: refused for scope before the REST request runs.
        $credential = $this->scenario->credential([Scope::McpUse, Scope::TemplatesRead]);

        $this->createDraft($credential, self::SENTINEL);

        $line = $this->onlyToolLine();
        $this->assertSame('tool_error', $line->context['outcome']);
        $this->assertNull($line->context['idempotency']);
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

    public function test_an_oauth_call_names_its_person_connection_and_token_by_opaque_references(): void
    {
        $person = User::factory()->create(['name' => 'Person '.self::SENTINEL, 'email' => self::SENTINEL.'@person.test']);
        $this->member($this->scenario->workspace, $person, WorkspaceRole::Owner);
        $tokens = $this->connectAgent($person, $this->scenario->workspace, 'mcp:use envelopes:read');
        $this->logged = [];

        $response = $this->mcp('Bearer '.$tokens['access_token'], 'tools/call', ['name' => 'whoami', 'arguments' => new stdClass])->assertOk();
        $line = $this->onlyToolLine();

        $this->assertMatchesRegularExpression('/^prs_[0-9a-f]{20}$/D', $line->context['person_ref']);
        $this->assertSame(LogPseudonym::person((int) $person->getKey()), $line->context['person_ref']);
        $connection = AgentConnection::query()->where('user_id', $person->getKey())->where('client_id', $tokens['client_id'])->value('public_id');
        $this->assertNotNull($connection);
        $this->assertSame($connection, $line->context['connection_id']);
        $this->assertMatchesRegularExpression('/^tok_[0-9a-f]{20}$/D', $line->context['token_ref']);
        $this->assertSame(LogPseudonym::token(self::tokenId($tokens['access_token'])), $line->context['token_ref']);
        $this->assertSame($response->headers->get('X-Request-Id'), $line->context['request_id']);

        // The MCP endpoint's own request writes no line of its own; whoami's in-process REST call
        // (GET /me) does, under the same request and the same references.
        $rest = $this->restLines();
        $this->assertCount(1, $rest);
        $this->assertSame('/api/v1/me', $rest[0]->context['route']);
        $this->assertSame('mcp', $rest[0]->context['via']);
        $this->assertNull($rest[0]->context['idempotency']);
        foreach (['request_id', 'oauth_client_id', 'person_ref', 'connection_id', 'token_ref'] as $field) {
            $this->assertSame($line->context[$field], $rest[0]->context[$field], $field);
        }

        $this->assertNothingLoggedContains($tokens['access_token']);
        $this->assertNothingLoggedContains($tokens['refresh_token']);
        $this->assertNothingLoggedContains(self::tokenId($tokens['access_token']));
        $this->assertNothingLoggedContains((string) $person->email);
        $this->assertNothingLoggedContains(self::SENTINEL);
    }

    public function test_an_oauth_write_logs_its_rest_call_under_the_same_request_and_connection(): void
    {
        $person = User::factory()->create(['name' => 'Person '.self::SENTINEL, 'email' => self::SENTINEL.'@person.test']);
        $this->member($this->scenario->workspace, $person, WorkspaceRole::Owner);
        $tokens = $this->connectAgent($person, $this->scenario->workspace, 'mcp:use envelopes:read envelopes:write templates:read');
        $this->logged = [];

        $response = $this->createDraft('Bearer '.$tokens['access_token'], self::SENTINEL);
        $this->assertFalse($response->json('result.isError'), (string) $response->getContent());

        $tool = $this->onlyToolLine();
        $rest = $this->restLines();
        $this->assertCount(1, $rest);
        $rest = $rest[0];

        $this->assertSame('first', $tool->context['idempotency']);
        $this->assertSame('first', $rest->context['idempotency']);
        $this->assertSame('mcp', $rest->context['via']);
        $this->assertSame('POST', $rest->context['method']);
        $this->assertSame(201, $rest->context['status']);
        $this->assertSame($response->headers->get('X-Request-Id'), $tool->context['request_id']);
        $this->assertSame($tool->context['request_id'], $rest->context['request_id']);

        foreach (['oauth_client_id', 'workspace_id', 'person_ref', 'connection_id', 'token_ref'] as $field) {
            $this->assertSame($tool->context[$field], $rest->context[$field], $field);
        }

        $this->assertNothingLoggedContains($tokens['access_token']);
        $this->assertNothingLoggedContains((string) $person->email);
        $this->assertNothingLoggedContains(self::SENTINEL);
    }

    public function test_a_token_refused_at_the_endpoint_is_logged_with_the_request_id_it_was_answered_with(): void
    {
        $person = User::factory()->create(['email' => self::SENTINEL.'@person.test']);
        $this->member($this->scenario->workspace, $person, WorkspaceRole::Owner);
        $tokens = $this->connectAgent($person, $this->scenario->workspace, 'mcp:use envelopes:read');
        // The person's account is disabled: the token's next call is refused.
        $person->forceFill(['disabled_at' => now()])->save();
        $this->logged = [];

        $response = $this->mcp('Bearer '.$tokens['access_token'], 'tools/call', ['name' => 'whoami', 'arguments' => new stdClass])
            ->assertUnauthorized();

        $refusals = array_values(array_filter(
            $this->logged,
            static fn (MessageLogged $message): bool => $message->message === 'OAuth access token authentication failed.',
        ));
        $this->assertCount(1, $refusals);
        $this->assertSame($response->headers->get('X-Request-Id'), $refusals[0]->context['request_id']);
        $this->assertNothingLoggedContains($tokens['access_token']);
        $this->assertNothingLoggedContains(self::SENTINEL);
    }

    private function createDraft(IssuedServiceCredential|string $credential, ?string $key, string $title = 'Draft'): TestResponse
    {
        return $this->mcp($credential, 'tools/call', [
            'name' => 'create_draft_from_template',
            'arguments' => [
                'template_version_id' => $this->templateVersion ??= $this->scenario->publishedTemplateVersion()->public_id,
                'title' => $title.' '.self::SENTINEL,
                'recipients' => [
                    ['id' => 'buyer', 'name' => 'Buyer '.self::SENTINEL, 'email' => self::SENTINEL.'@buyer.test'],
                    ['id' => 'seller', 'name' => 'Seller '.self::SENTINEL, 'email' => self::SENTINEL.'@seller.test'],
                ],
                ...($key === null ? [] : ['idempotency_key' => $key]),
            ],
        ])->assertOk();
    }

    /** The access token's id, its `jti` claim. */
    private static function tokenId(string $jwt): string
    {
        $claims = json_decode((string) base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);

        return (string) $claims['jti'];
    }

    /** @return list<MessageLogged> */
    private function restLines(): array
    {
        return array_values(array_filter(
            $this->logged,
            static fn (MessageLogged $message): bool => $message->message === LogAgentRequest::MESSAGE,
        ));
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

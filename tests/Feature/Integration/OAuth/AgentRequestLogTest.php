<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\OAuth;

use App\Domain\Delivery\Outbound\DestinationPolicy;
use App\Domain\Delivery\Outbound\HostResolver;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\OAuth\AgentConnection;
use App\Domain\Identity\OAuth\LogPseudonym;
use App\Http\Middleware\Api\LogAgentRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeHostResolver;
use Tests\Support\InteractsWithAgentOAuth;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * One `API agent request` line per REST request an OAuth caller makes (docs/api/native-v1.md,
 * "Observability"): the route's template, status, timing, how it arrived, the request id, the
 * idempotency outcome of a write, and the grant by opaque references; never the token, the
 * person's name or email address, the idempotency key, the path's ids, the query or the body.
 */
final class AgentRequestLogTest extends TestCase
{
    use InteractsWithAgentOAuth;
    use RefreshDatabase;

    /** Put into the person, the query, the body and the idempotency key; must never reach a log. */
    private const SENTINEL = 'zq-sentinel-5c1d';

    private NativeApiScenario $scenario;

    private User $person;

    /** @var array{access_token: string, refresh_token: string, client_id: string} */
    private array $tokens;

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Creating a webhook endpoint resolves its host; a fixed answer table, as the webhook
        // endpoint suite uses.
        $this->app->instance(HostResolver::class, new FakeHostResolver(['receiver.example.test' => ['198.51.100.20']]));
        $this->app->forgetInstance(DestinationPolicy::class);

        $this->scenario = NativeApiScenario::create();
        $this->person = User::factory()->create(['name' => 'Person '.self::SENTINEL, 'email' => self::SENTINEL.'@person.test']);
        $this->member($this->scenario->workspace, $this->person, WorkspaceRole::Owner);
        $this->tokens = $this->connectAgent($this->person, $this->scenario->workspace, 'envelopes:read webhooks:manage', ['resource' => $this->restResource()]);

        Log::listen(function (MessageLogged $message): void {
            $this->logged[] = $message;
        });
    }

    public function test_a_read_is_logged_with_its_route_template_its_request_and_opaque_references(): void
    {
        $response = $this->getJson('/api/v1/me?probe='.self::SENTINEL, self::bearer($this->tokens['access_token']))->assertOk();

        $line = $this->onlyLine();
        $this->assertSame('info', $line->level);
        $this->assertSame([
            'method' => 'GET',
            'route' => '/api/v1/me',
            'status' => 200,
            'via' => 'rest',
            'request_id' => $response->headers->get('X-Request-Id'),
            'caller_kind' => 'oauth',
            'workspace_id' => (int) $this->scenario->workspace->getKey(),
            'oauth_client_id' => $this->tokens['client_id'],
            'person_ref' => LogPseudonym::person((int) $this->person->getKey()),
            'connection_id' => $this->connectionId(),
            'token_ref' => LogPseudonym::token($this->tokenId()),
            'idempotency' => null,
        ], array_diff_key($line->context, ['duration_ms' => true]));
        $this->assertIsFloat($line->context['duration_ms']);
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/D', (string) $response->headers->get('X-Request-Id'));
        $this->assertNotNull($line->context['connection_id']);

        $this->assertNothingSensitiveLogged();
    }

    public function test_a_route_is_logged_as_its_template_never_with_the_ids_in_its_path(): void
    {
        $missing = '01J0000000000000000000000A';

        $this->getJson('/api/v1/envelopes/'.$missing, self::bearer($this->tokens['access_token']))->assertNotFound();

        $line = $this->onlyLine();
        $this->assertSame('/api/v1/envelopes/{envelope}', $line->context['route']);
        $this->assertSame(404, $line->context['status']);
        $this->assertNothingLoggedContains($missing);
        $this->assertNothingSensitiveLogged();
    }

    public function test_each_write_reports_what_the_idempotency_layer_did_and_never_the_key(): void
    {
        $first = $this->createEndpoint(self::SENTINEL)->assertCreated();
        $this->createEndpoint(self::SENTINEL)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
        $this->createEndpoint(self::SENTINEL, description: 'Another receiver')->assertStatus(422);
        $this->createEndpoint(null)->assertCreated();

        $lines = $this->lines();
        $this->assertSame(['first', 'replayed', 'refused', 'none'], array_map(
            static fn (MessageLogged $line): ?string => $line->context['idempotency'],
            $lines,
        ));
        $this->assertSame(['/api/v1/webhooks/endpoints'], array_values(array_unique(array_map(
            static fn (MessageLogged $line): string => $line->context['route'],
            $lines,
        ))));
        $this->assertSame([201, 201, 422, 201], array_map(static fn (MessageLogged $line): int => $line->context['status'], $lines));

        // The webhook secret the first call answered is not logged either.
        $this->assertIsString($first->json('secret'));
        $this->assertNothingLoggedContains((string) $first->json('secret'));
        $this->assertNothingSensitiveLogged();
    }

    public function test_a_service_credential_writes_no_agent_line_and_still_gets_a_request_id(): void
    {
        $response = $this->getJson('/api/v1/me', NativeApiScenario::headers($this->scenario->credential([Scope::EnvelopesRead])))->assertOk();

        $this->assertSame([], $this->lines());
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/D', (string) $response->headers->get('X-Request-Id'));
    }

    private function createEndpoint(?string $key, string $description = 'Synthetic receiver'): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/webhooks/endpoints', [
            'url' => 'https://receiver.example.test/hooks/'.self::SENTINEL,
            'description' => $description.' '.self::SENTINEL,
            'event_filter' => ['signing_request.completed'],
        ], self::bearer($this->tokens['access_token']) + ($key === null ? [] : ['Idempotency-Key' => $key]));
    }

    private function connectionId(): ?string
    {
        $id = AgentConnection::query()
            ->where('user_id', $this->person->getKey())
            ->where('client_id', $this->tokens['client_id'])
            ->value('public_id');

        return is_string($id) ? $id : null;
    }

    /** The access token's id, its `jti` claim. */
    private function tokenId(): string
    {
        $payload = explode('.', $this->tokens['access_token'])[1];
        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);

        return (string) $claims['jti'];
    }

    /** @return list<MessageLogged> */
    private function lines(): array
    {
        return array_values(array_filter(
            $this->logged,
            static fn (MessageLogged $message): bool => $message->message === LogAgentRequest::MESSAGE,
        ));
    }

    private function onlyLine(): MessageLogged
    {
        $lines = $this->lines();
        $this->assertCount(1, $lines);

        return $lines[0];
    }

    private function assertNothingSensitiveLogged(): void
    {
        $this->assertNothingLoggedContains($this->tokens['access_token']);
        $this->assertNothingLoggedContains($this->tokens['refresh_token']);
        $this->assertNothingLoggedContains($this->tokenId());
        $this->assertNothingLoggedContains((string) $this->person->email);
        $this->assertNothingLoggedContains(self::SENTINEL);
    }

    /** Every line logged during the test, its message and its whole context. */
    private function assertNothingLoggedContains(string $needle): void
    {
        $this->assertNotEmpty($this->logged);

        foreach ($this->logged as $message) {
            $this->assertStringNotContainsString($needle, $message->message);
            $this->assertStringNotContainsString($needle, (string) json_encode($message->context, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
    }
}

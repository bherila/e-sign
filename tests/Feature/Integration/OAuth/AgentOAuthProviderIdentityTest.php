<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\OAuth;

use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Identity\OAuth\AgentConnection;
use App\Domain\Identity\OAuth\AgentConnections;
use App\Models\User;
use BWH\Auth\OAuth\Server\ProviderIdentityTokens;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakesProviderIdentity;
use Tests\Support\InteractsWithAgentOAuth;
use Tests\Support\InteractsWithMcp;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * Provider identity enforcement on an agent's OAuth credentials (docs/operations/provider-identity.md,
 * "Agent OAuth credentials"): the identity provider ending a person ends the tokens their agents hold.
 *
 * Each credential is stamped at consent with the provider subject, credential generation and
 * recovery epoch of the browser session that approved it. A read compares that stamp with the
 * provider's answer as shared by every credential of the person (fresh for under 60 seconds);
 * a write and a refresh ask the provider afresh. Everything here is synthetic: one fake provider
 * on a reserved host, an opaque subject, addresses under example.test.
 */
final class AgentOAuthProviderIdentityTest extends TestCase
{
    use FakesProviderIdentity;
    use InteractsWithAgentOAuth;
    use InteractsWithMcp;
    use RefreshDatabase;

    protected array $envOverrides = ['ESIGN_AUTH_MODE' => 'sso'];

    private const SUBJECT = 'b7c2d0de-0000-4000-8000-0000000000a1';

    private const REST_SCOPE = 'envelopes:read envelopes:write';

    /** Past the package's freshness window (strictly under 60 seconds). */
    private const PAST_FRESHNESS_SECONDS = 61;

    private NativeApiScenario $scenario;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
    }

    // ------------------------------------------------------------------ baseline

    public function test_a_token_is_stamped_at_consent_and_an_active_identity_reads_and_writes(): void
    {
        $tokens = $this->connectedRestAgent();

        $row = DB::table('oauth_access_tokens')->sole();
        $this->assertSame(self::SUBJECT, $row->{ProviderIdentityTokens::SUBJECT_COLUMN});
        $this->assertSame(1, (int) $row->{ProviderIdentityTokens::GENERATION_COLUMN});

        $this->read($tokens)->assertOk();
        $this->assertWriteReachedTheApplication($this->write($tokens));
    }

    // ------------------------------------------------------------------ (1) upstream disablement

    public function test_disabling_the_person_at_the_provider_ends_the_token_and_its_refresh(): void
    {
        $tokens = $this->connectedRestAgent();
        $this->read($tokens)->assertOk();

        $this->disableProviderIdentity(self::SUBJECT);
        $this->travel(self::PAST_FRESHNESS_SECONDS)->seconds();

        $this->assertRefused($this->read($tokens));
        $this->assertRefused($this->write($tokens));
        $this->refresh($tokens)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    // ------------------------------------------------------------------ (2) grant removal

    public function test_removing_the_persons_grant_to_this_application_at_the_provider_ends_the_token(): void
    {
        $tokens = $this->connectedRestAgent();

        // The status endpoint is called with this application's own client credential, and the
        // provider answers a person with no grant to that client as inactive: on the wire, an
        // ungrant is the same answer as a disable, and it ends the token the same way.
        $this->disableProviderIdentity(self::SUBJECT);

        // A write does not wait for the shared observation to go stale.
        $this->assertRefused($this->write($tokens));

        $this->travel(self::PAST_FRESHNESS_SECONDS)->seconds();
        $this->assertRefused($this->read($tokens));
    }

    public function test_disconnecting_the_agent_here_ends_the_token_without_asking_the_provider(): void
    {
        $tokens = $this->connectedRestAgent();
        $this->read($tokens)->assertOk();

        // The application's own grant removal: Connected agents → Disconnect.
        app(AgentConnections::class)->disconnect($this->scenario->workspace, AgentConnection::query()->sole(), $this->person);

        // Even with the provider unreachable, a revoked token is refused, never a 503.
        $this->takeProviderOffline();
        $before = $this->providerStatusRequests;

        $this->assertRefused($this->read($tokens));
        $this->assertRefused($this->write($tokens));
        $this->refresh($tokens)->assertStatus(400);
        $this->assertSame($before, $this->providerStatusRequests);
    }

    // ------------------------------------------------------------------ (3) reset and recovery

    public function test_a_credential_reset_at_the_provider_ends_the_token_and_a_new_consent_works(): void
    {
        $tokens = $this->connectedRestAgent();

        // A password or credential reset moves the person to a new generation. The token keeps
        // the generation it was issued under, and is never moved to the new one.
        $this->providerIdentity(self::SUBJECT, 2);
        $this->travel(self::PAST_FRESHNESS_SECONDS)->seconds();

        $this->assertRefused($this->read($tokens));
        $this->refresh($tokens)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // Signing in again at the new generation and consenting again issues a working token.
        $this->signInThroughProvider(self::SUBJECT, 2)->assertRedirect();
        $again = $this->connectAgent($this->person, $this->scenario->workspace, self::REST_SCOPE, ['resource' => $this->restResource()]);
        $this->read($again)->assertOk();
        $this->assertRefused($this->read($tokens));
    }

    public function test_a_provider_restore_that_raises_the_recovery_epoch_ends_the_token(): void
    {
        $this->providerRecoveryEpoch(1);
        $tokens = $this->connectedRestAgent();

        $this->assertSame(1, (int) DB::table('oauth_access_tokens')->sole()->{ProviderIdentityTokens::EPOCH_COLUMN});
        $this->read($tokens)->assertOk();

        // Restored from a backup: the generation is back where it was, the epoch is raised.
        $this->providerRecoveryEpoch(2);
        $this->travel(self::PAST_FRESHNESS_SECONDS)->seconds();

        $this->assertRefused($this->read($tokens));
        $this->refresh($tokens)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    // ------------------------------------------------------------------ (4) provider outage

    public function test_during_a_provider_outage_reads_ride_the_shared_observation_then_answer_a_retryable_503(): void
    {
        $tokens = $this->connectedRestAgent();
        $this->takeProviderOffline();

        // The observation consent made is under 60 seconds old: a read relies on it.
        $this->read($tokens)->assertOk();

        // A write never relies on it, so it answers the outage at once.
        $this->assertUnavailable($this->write($tokens));

        // Once the observation is stale, reads fail closed too, retryably. Nothing is revoked.
        $this->travel(self::PAST_FRESHNESS_SECONDS)->seconds();
        $this->assertUnavailable($this->read($tokens));

        // A refresh during the outage is refused before the grant consumes anything...
        $this->assertUnavailable($this->refresh($tokens));

        // ...so the same refresh token works once the provider answers again.
        $this->takeProviderOffline(false);
        $refreshed = $this->refresh($tokens)->assertOk()->json();
        $this->read(['access_token' => (string) $refreshed['access_token']])->assertOk();
    }

    public function test_during_a_provider_outage_the_mcp_endpoint_answers_a_retryable_503_once_the_observation_is_stale(): void
    {
        [$tokens] = $this->connected('mcp:use envelopes:read envelopes:write templates:read');
        $authorization = 'Bearer '.$tokens['access_token'];
        $this->takeProviderOffline();

        // Within the window the endpoint and its read tools work; a write tool asks afresh and
        // reports the outage as a retryable tool error. Nothing is written.
        $this->mcp($authorization, 'tools/list')->assertOk();
        $refused = $this->mcpToolError($this->mcpCall($authorization, 'create_draft_from_template', [
            'template_version_id' => $this->scenario->publishedTemplateVersion()->public_id,
            'values' => ['agreement_effective_date' => '2026-07-01'],
        ]));
        $this->assertSame('identity_provider_unavailable', $refused['code']);
        $this->assertTrue($refused['details']['retryable'] ?? false);
        $this->assertSame(0, DB::table('envelopes')->count());

        $this->travel(self::PAST_FRESHNESS_SECONDS)->seconds();
        $this->app['auth']->forgetGuards();
        $this->assertUnavailable($this->mcp($authorization, 'tools/list'));
    }

    // ------------------------------------------------------------------ (5) freshness on privileged writes

    public function test_a_rest_write_asks_the_provider_afresh_while_a_read_uses_the_shared_observation(): void
    {
        $tokens = $this->connectedRestAgent();
        $this->read($tokens)->assertOk();

        // A reset at the provider, with no time passing: the shared observation still says
        // generation 1.
        $this->providerIdentity(self::SUBJECT, 2);
        $before = $this->providerStatusRequests;

        $this->read($tokens)->assertOk();
        $this->assertSame($before, $this->providerStatusRequests, 'A read within the window asks nobody.');

        $this->assertRefused($this->write($tokens));
        $this->assertSame($before + 1, $this->providerStatusRequests, 'A write asks the provider itself.');
    }

    public function test_an_mcp_write_tool_asks_the_provider_afresh_while_read_tools_use_the_shared_observation(): void
    {
        [$tokens] = $this->connected('mcp:use envelopes:read envelopes:write templates:read');
        $authorization = 'Bearer '.$tokens['access_token'];

        $this->assertNotSame([], $this->mcpToolNames($authorization));

        $this->providerIdentity(self::SUBJECT, 2);
        $before = $this->providerStatusRequests;

        // Every MCP message is a POST; a read tool is still a read.
        $this->assertFalse($this->mcpCall($authorization, 'whoami')['isError'] ?? false);
        $this->assertSame($before, $this->providerStatusRequests);

        $refused = $this->mcpToolError($this->mcpCall($authorization, 'create_draft_from_template', [
            'template_version_id' => $this->scenario->publishedTemplateVersion()->public_id,
            'values' => ['agreement_effective_date' => '2026-07-01'],
        ]));
        $this->assertSame('invalid_credential', $refused['code']);
        $this->assertSame($before + 1, $this->providerStatusRequests);
        $this->assertSame(0, DB::table('envelopes')->count(), 'Nothing was written.');
    }

    public function test_with_enforcement_off_a_write_never_asks_the_provider(): void
    {
        $tokens = $this->connectedRestAgent();
        config(['bherila-auth.provider_identity.enabled' => false]);
        $this->providerIdentity(self::SUBJECT, 2);
        $before = $this->providerStatusRequests;

        $this->assertWriteReachedTheApplication($this->write($tokens));
        $this->assertSame($before, $this->providerStatusRequests);
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{access_token: string, refresh_token: string, client_id: string} */
    private function connectedRestAgent(): array
    {
        return $this->connected(self::REST_SCOPE, ['resource' => $this->restResource()])[0];
    }

    /**
     * A bound administrator signed in through the provider, consenting to an agent for their
     * workspace, with enforcement on.
     *
     * @param  array<string, string>  $extra
     * @return array{0: array{access_token: string, refresh_token: string, client_id: string}, 1: Workspace}
     */
    private function connected(string $scope, array $extra = []): array
    {
        $this->fakeProviderIdentity();
        $this->providerIdentity(self::SUBJECT, 1);

        $this->scenario = NativeApiScenario::create();
        $this->person = $this->boundUser(self::SUBJECT);
        $this->member($this->scenario->workspace, $this->person, WorkspaceRole::Owner);

        $this->signInThroughProvider(self::SUBJECT, 1)->assertRedirect();

        return [$this->connectAgent($this->person, $this->scenario->workspace, $scope, $extra), $this->scenario->workspace];
    }

    /** @param  array{access_token: string}  $tokens */
    private function read(array $tokens): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson('/api/v1/me', self::bearer($tokens['access_token']));
    }

    /**
     * An envelope with no body: a request that reaches the application is refused by validation,
     * one that does not is refused before it.
     *
     * @param  array{access_token: string}  $tokens
     */
    private function write(array $tokens): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/envelopes', [], self::bearer($tokens['access_token']) + ['Idempotency-Key' => 'synthetic-'.bin2hex(random_bytes(4))]);
    }

    /** @param  array{client_id: string, refresh_token: string}  $tokens */
    private function refresh(array $tokens): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $tokens['client_id'],
            'refresh_token' => $tokens['refresh_token'],
            'resource' => $this->restResource(),
        ], ['Accept' => 'application/json']);
    }

    private function assertRefused(TestResponse $response): void
    {
        $response->assertUnauthorized()->assertJsonPath('error.code', 'invalid_credential');
    }

    /** Fail closed and retryable, on the REST API's own error shape and on the token endpoint's. */
    private function assertUnavailable(TestResponse $response): void
    {
        $response->assertStatus(503)->assertHeader('Retry-After', '30');

        if ($response->json('error.code') !== null) {
            $response->assertJsonPath('error.code', 'identity_provider_unavailable')
                ->assertJsonPath('error.details.retryable', true);
        } else {
            $response->assertJsonPath('error', 'temporarily_unavailable');
        }
    }

    private function assertWriteReachedTheApplication(TestResponse $response): void
    {
        $response->assertUnprocessable();
    }
}

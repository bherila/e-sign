<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Domain\Identity\Models\IdentityBinding;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use BWH\Auth\Models\AuthAuditLog;
use BWH\Auth\OAuth\AuthenticationRequirement;
use BWH\Auth\OAuth\ProviderApplications;
use BWH\Auth\OAuth\Session\AuthenticationContext;
use BWH\Auth\OAuth\Session\ProviderIdentityPolicy;
use BWH\Auth\OAuth\Session\ProviderIdentityStatusClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Administrator single sign-on: what the callback is allowed to conclude from a provider
 * response, and what it must refuse to conclude.
 *
 * The negative cases carry most of the weight. A callback that accepts a replayed
 * authorization code, or that decides who somebody is from the email address the provider
 * happened to send, is a working login and a broken one at the same time — it passes every
 * happy-path test there is.
 */
class OAuthLoginTest extends TestCase
{
    use RefreshDatabase;

    protected array $envOverrides = ['ESIGN_AUTH_MODE' => 'sso'];

    private const ISSUER = 'example-provider';

    private const BASE_URL = 'https://identity.example.test';

    private const SUBJECT = 'a4e1c0de-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        // Restated in full to make the synthetic provider endpoints explicit.
        config(['bherila-auth.oauth_client' => [
            'provider' => self::ISSUER,
            'base_url' => self::BASE_URL,
            'client_id' => 'esign-client',
            'client_secret' => 'client-secret',
            'redirect_uri' => 'http://localhost/auth/callback',
            'scope' => 'identity:read',
            'authorize_path' => '/oauth/authorize',
            'token_path' => '/oauth/token',
            'identity_path' => '/api/oauth/user',
            'end_session_path' => '/oauth/end-session',
        ]]);
    }

    // ------------------------------------------------------------------ the redirect

    public function test_the_redirect_starts_an_authorization_code_flow_with_state_and_pkce(): void
    {
        $response = $this->get('/auth/redirect');

        $response->assertRedirectContains(self::BASE_URL.'/oauth/authorize?');
        $response->assertSessionHas('oauth.login.state');
        $response->assertSessionHas('oauth.login.code_verifier');

        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->assertSame('code', $query['response_type']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame('esign-client', $query['client_id']);
        $this->assertSame(session('oauth.login.state'), $query['state']);
        $this->assertNotSame(session('oauth.login.code_verifier'), $query['code_challenge']);
    }

    /** @return array<string, array{bool}> */
    public static function entryDenialRequests(): array
    {
        return ['browser' => [false], 'json' => [true]];
    }

    #[DataProvider('entryDenialRequests')]
    public function test_a_denied_started_login_ends_the_previous_local_identity_and_refreshes_only_its_status(bool $json): void
    {
        config(['bherila-auth.provider_identity.enabled' => true, 'cache.default' => 'array']);
        $denied = User::factory()->create(['disabled_at' => now()]);
        IdentityBinding::create(['user_id' => $denied->getKey(), 'issuer' => self::ISSUER,
            'subject' => self::SUBJECT, 'last_seen_at' => null]);
        $previous = User::factory()->create();
        $this->fakeProvider(['email_verified' => true, 'auth_time' => now()->getTimestamp()]);
        $requirement = new AuthenticationRequirement(maxAge: 0);
        $start = $this->actingAs($previous)->withSession([AuthenticationContext::PENDING_KEY => $requirement->toArray()])
            ->get('/auth/redirect')->assertRedirectContains(self::BASE_URL.'/oauth/authorize?');
        parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
        $context = app(ProviderIdentityStatusClient::class)->context();
        $key = 'bherila_auth:provider_identity:'.$context.':'.hash('sha256', self::SUBJECT);
        $otherKey = 'bherila_auth:provider_identity:'.$context.':'.hash('sha256', 'other-synthetic-subject');
        $negative = ['generation' => null, 'epoch' => null, 'checked_at' => now()->getTimestamp()];
        Cache::put($key, $negative, 60);
        Cache::put($otherKey, $negative, 60);
        $this->withHeaders($json ? ['Accept' => 'application/json'] : []);
        $response = $this->actingAs($previous)->withSession([ProviderApplications::SESSION_KEY => [['key' => 'synthetic']]])
            ->get('/auth/callback?'.http_build_query(['code' => 'synthetic-code', 'state' => $query['state'],
                'redirect' => 'https://untrusted.example.test', 'subject' => 'other-synthetic-subject']));
        if ($json) {
            $response->assertForbidden();
        } else {
            $response->assertRedirect(self::BASE_URL.'/applications?access_denied=1');
        }
        $response->assertSessionMissing(ProviderApplications::SESSION_KEY)->assertSessionMissing('bherila_auth.provider_session');
        $this->assertGuest();
        $this->assertNull(Cache::get($key));
        $this->assertSame($negative, Cache::get($otherKey));
        Http::assertSentCount(2);
        // verify() stamps the check with Carbon::now(); without a frozen clock, a second
        // boundary between that and the expected value below fails the comparison by one.
        $this->freezeTime();
        Http::fake([self::BASE_URL.'/api/reconciliation/identity-status' => Http::response([
            'contract_version' => 1, 'active' => true, 'subject' => self::SUBJECT, 'credential_version' => 7])]);
        $this->assertSame(now()->getTimestamp(), app(ProviderIdentityPolicy::class)->verify(self::SUBJECT, 7));
        Http::assertSentCount(1);
    }

    public function test_an_authenticated_launch_preserves_explicit_pending_reauthentication(): void
    {
        $user = User::factory()->create();
        $requirement = new AuthenticationRequirement(maxAge: 0);
        $response = $this->actingAs($user)->withSession([AuthenticationContext::PENDING_KEY => $requirement->toArray()])
            ->get('/auth/redirect')->assertRedirectContains(self::BASE_URL.'/oauth/authorize?');
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('0', $query['max_age']);
    }

    public function test_a_disabled_local_identity_cannot_shortcut_a_new_launch(): void
    {
        $this->actingAs(User::factory()->create(['disabled_at' => now()]))->get('/auth/redirect')
            ->assertRedirectContains(self::BASE_URL.'/oauth/authorize?');
    }

    public function test_the_sign_in_page_offers_single_sign_on_and_no_password_form(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('href="'.route('auth.redirect').'"', false)
            ->assertSee('Sign in with single sign-on')
            ->assertDontSee('name="password"', false)
            ->assertDontSee('id="sign-in"', false);
    }

    public function test_the_server_rendered_sso_action_keeps_status_and_escaped_errors_visible(): void
    {
        $this->withSession(['status' => 'Session ended.'])->get('/login')->assertOk()
            ->assertSee('Session ended.')
            ->assertSee('href="'.route('auth.redirect').'"', false);

        $this->view('auth.sign-in', [
            'mode' => 'sso',
            'ssoUrl' => route('auth.redirect'),
            'loginUrl' => '',
            'errors' => (new ViewErrorBag)->put('default', new MessageBag(['email' => '<b>Sign in again</b>'])),
        ])->assertSee('Could not sign you in')
            ->assertSee('<b>Sign in again</b>')
            ->assertDontSee('<b>Sign in again</b>', false)
            ->assertSee('href="'.route('auth.redirect').'"', false);
    }

    public function test_an_authenticated_launch_opens_the_dashboard_without_starting_another_flow(): void
    {
        $user = User::factory()->create();
        Http::fake();

        $this->actingAs($user)->get('/auth/redirect')
            ->assertRedirect(route('dashboard'))
            ->assertSessionMissing('oauth.login.state')
            ->assertSessionMissing('oauth.login.code_verifier');

        $this->assertAuthenticatedAs($user);
        Http::assertNothingSent();
    }

    public function test_a_guest_launch_uses_its_own_pkce_verifier_and_keeps_the_intended_page(): void
    {
        $this->fakeProvider();
        $start = $this->withSession(['url.intended' => route('dashboard', ['all' => 1])])->get('/auth/redirect');
        $start->assertRedirectContains(self::BASE_URL.'/oauth/authorize?');
        parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
        $verifier = session('oauth.login.code_verifier');
        $this->assertIsString($verifier);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), $query['code_challenge']);

        $this->get('/auth/callback?'.http_build_query(['state' => $query['state'], 'code' => 'synthetic-code']))
            ->assertRedirect(route('dashboard', ['all' => 1]));

        $this->assertAuthenticated();
        Http::assertSent(fn ($request): bool => $request->url() === self::BASE_URL.'/oauth/token'
            && $request['code_verifier'] === $verifier);
    }

    public function test_a_started_launch_rejects_a_missing_or_mismatched_callback_state(): void
    {
        Http::fake();
        foreach ([null, 'forged-state'] as $state) {
            $this->get('/auth/redirect')->assertRedirectContains(self::BASE_URL.'/oauth/authorize?');
            $query = $state === null ? ['code' => 'synthetic-code'] : ['code' => 'synthetic-code', 'state' => $state];

            $this->get('/auth/callback?'.http_build_query($query))->assertForbidden();

            $this->assertGuest();
            Http::assertNothingSent();
        }
    }

    // ------------------------------------------------------------------ the happy paths

    public function test_an_unknown_subject_is_admitted_and_given_no_workspace_at_all(): void
    {
        $this->fakeProvider();

        $this->completeCallback()->assertRedirect(route('dashboard'));

        $binding = IdentityBinding::query()->forIssuerSubject(self::ISSUER, self::SUBJECT)->firstOrFail();
        $user = $binding->user;

        $this->assertAuthenticatedAs($user);
        $this->assertSame('Synthetic Operator', $user->name);
        $this->assertSame('synthetic@example.test', $user->email);
        $this->assertNotNull($binding->last_seen_at);

        // The whole of "first login is not an administrator": admitted, and given nothing.
        $this->assertSame(0, $user->workspaceMemberships()->count());
        $this->assertDatabaseCount('workspace_memberships', 0);

        // And the landing page says so rather than showing an empty table.
        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('You do not belong to a workspace yet');

        $this->assertDatabaseHas('esign_audit_events', [
            'action' => 'identity.user_provisioned',
            'subject_id' => (string) $user->getKey(),
        ]);
    }

    public function test_an_existing_binding_signs_in_and_the_provider_refreshes_the_placeholder_details(): void
    {
        // The shape `esign:bootstrap-owner` leaves behind: a placeholder row, a binding, an
        // owner membership, and no sign-in yet.
        $user = User::factory()->create([
            'name' => 'Pending owner (a4e1c0de…)',
            'email' => 'sso-placeholder@invalid',
        ]);
        IdentityBinding::create([
            'user_id' => $user->getKey(),
            'issuer' => self::ISSUER,
            'subject' => self::SUBJECT,
            'last_seen_at' => null,
        ]);
        $workspace = Workspace::factory()->create();
        $workspace->memberships()->create(['user_id' => $user->getKey(), 'role' => 'owner']);

        $this->fakeProvider();

        $this->completeCallback()->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user->fresh());
        $this->assertDatabaseCount('users', 1);

        $user->refresh();
        $this->assertSame('Synthetic Operator', $user->name);
        $this->assertSame('synthetic@example.test', $user->email);
        $this->assertNotNull($user->identityBindings()->sole()->last_seen_at);

        $this->get('/dashboard?all=1')
            ->assertOk()
            ->assertSee('Your workspaces')
            ->assertSee($workspace->name);
    }

    public function test_an_owner_opening_the_members_link_returns_to_that_workspace_after_sso(): void
    {
        $owner = User::factory()->create();
        IdentityBinding::create(['user_id' => $owner->getKey(), 'issuer' => self::ISSUER, 'subject' => self::SUBJECT]);
        $workspace = Workspace::factory()->create(['name' => 'Synthetic Workspace']);
        $workspace->memberships()->create(['user_id' => $owner->getKey(), 'role' => 'owner']);
        $this->fakeProvider();

        $members = url("/workspaces/{$workspace->public_id}/members");
        $this->get($members)->assertRedirect(route('login'));
        $this->get('/login')->assertOk()->assertSee(route('auth.redirect'));
        $start = $this->get('/auth/redirect')->assertRedirectContains(self::BASE_URL.'/oauth/authorize?');
        parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->get('/auth/callback?'.http_build_query(['state' => $query['state'], 'code' => 'synthetic-code']))
            ->assertRedirect($members);
        $this->assertAuthenticatedAs($owner);
        $this->get($members)->assertOk()->assertSee('Members of Synthetic Workspace');
    }

    public function test_the_application_list_is_remembered_server_side(): void
    {
        $apps = [['key' => 'other', 'name' => 'Other Application', 'url' => 'https://other.example.test']];

        $this->fakeProvider(['apps' => $apps]);

        $this->completeCallback();

        $this->assertSame($apps, ProviderApplications::forRequest(request()));
        $this->assertSame($apps, session(ProviderApplications::SESSION_KEY));
    }

    public function test_a_successful_login_is_recorded_in_the_authentication_audit_trail(): void
    {
        $this->fakeProvider();
        $this->completeCallback();

        $this->assertDatabaseHas('auth_audit_log', [
            'event' => AuthAuditLog::EVENT_LOGIN_SUCCEEDED,
            'auth_method' => 'oauth',
            'succeeded' => true,
        ]);
    }

    // ------------------------------------------------------------------ email is not identity

    public function test_a_person_whose_accounts_were_merged_at_the_provider_keeps_their_account(): void
    {
        $binding = $this->bind('former');
        $this->fakeProvider(['former_subjects' => ['former']]);

        $this->completeCallback()->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($binding->user);
        $this->assertSame(self::SUBJECT, $binding->fresh()?->subject);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('esign_audit_events', ['action' => 'identity.binding_moved', 'subject_id' => (string) $binding->user_id]);
    }

    public function test_several_former_accounts_are_refused_rather_than_guessed_between(): void
    {
        $this->bind('former-a');
        $this->bind('former-b');
        $this->fakeProvider(['former_subjects' => ['former-a', 'former-b']]);

        $this->completeCallback()->assertConflict();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 2);
    }

    public function test_the_scheduled_command_moves_merged_bindings_and_leaves_two_used_accounts_alone(): void
    {
        $moved = $this->bind('former');
        $this->bind('used-former');
        $this->bind('used-current');
        $first = '00000000-0000-4000-8000-000000000001';
        $second = '00000000-0000-4000-8000-000000000002';
        Http::fake([
            self::BASE_URL.'/api/reconciliation/identity-merges/*' => Http::response(['contract_version' => 1, 'acknowledgement' => ['acknowledged_at' => '2027-01-01T00:00:00.000000Z']]),
            self::BASE_URL.'/api/reconciliation/identity-merges*' => Http::response(['contract_version' => 1, 'has_more' => false, 'data' => [
                ['id' => $first, 'subject' => 'former', 'into_subject' => 'current', 'merged_at' => '2027-01-01T00:00:00.000000Z'],
                ['id' => $second, 'subject' => 'used-former', 'into_subject' => 'used-current', 'merged_at' => '2027-01-01T00:00:00.000000Z'],
            ]]),
        ]);
        config(['bherila-auth.identity_tombstones.requests_per_minute' => 0]);

        $this->artisan('esign:identity:consume-merges')->assertFailed();

        $this->assertSame('current', $moved->fresh()?->subject);
        $this->assertEqualsCanonicalizing(['current', 'used-former', 'used-current'], IdentityBinding::query()->pluck('subject')->all());
        Http::assertSent(fn ($request): bool => $request->method() === 'PUT' && str_contains($request->url(), $first));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), $second));
        // Other package commands still read user rows.
        $this->assertNull(config('bherila-auth.oauth_login.accounts'));
    }

    private function bind(string $subject): IdentityBinding
    {
        return IdentityBinding::create(['user_id' => User::factory()->create()->id, 'issuer' => self::ISSUER, 'subject' => $subject]);
    }

    public function test_a_second_subject_reporting_the_same_address_becomes_a_second_account(): void
    {
        $first = User::factory()->create(['name' => 'First Person', 'email' => 'shared@example.test']);
        IdentityBinding::create([
            'user_id' => $first->getKey(),
            'issuer' => self::ISSUER,
            'subject' => 'subject-one',
            'last_seen_at' => now(),
        ]);

        // Same address, different subject. These are two people until the provider says
        // otherwise, and the provider has not said otherwise — it has only sent an address.
        $this->fakeProvider(['sub' => 'subject-two', 'name' => 'Second Person', 'email' => 'shared@example.test']);

        $this->completeCallback()->assertRedirect(route('dashboard'));

        $this->assertSame(2, User::where('email', 'shared@example.test')->count());

        $second = IdentityBinding::query()->forIssuerSubject(self::ISSUER, 'subject-two')->firstOrFail()->user;
        $this->assertNotSame($first->getKey(), $second->getKey());
        $this->assertAuthenticatedAs($second);

        // The first account is untouched: not renamed, not re-bound, not signed in as.
        $first->refresh();
        $this->assertSame('First Person', $first->name);
        $this->assertSame('subject-one', $first->identityBindings()->sole()->subject);
    }

    public function test_a_local_account_with_the_same_address_is_not_adopted(): void
    {
        $local = User::factory()->create(['name' => 'Local Operator', 'email' => 'synthetic@example.test']);

        $this->fakeProvider();

        $this->completeCallback();

        $bound = IdentityBinding::query()->forIssuerSubject(self::ISSUER, self::SUBJECT)->firstOrFail()->user;

        $this->assertNotSame($local->getKey(), $bound->getKey());
        $this->assertSame(0, $local->identityBindings()->count());
        $this->assertAuthenticatedAs($bound);
    }

    // ------------------------------------------------------------------ refusals

    public function test_a_mismatched_state_is_refused_before_the_code_is_redeemed(): void
    {
        $this->fakeProvider();

        $this->withSession([
            'oauth.login.state' => 'expected-state',
            'oauth.login.code_verifier' => 'expected-verifier',
        ])->get('/auth/callback?state=forged-state&code=authorization-code')
            ->assertForbidden();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        Http::assertNothingSent();
    }

    public function test_a_callback_with_no_session_state_is_refused(): void
    {
        $this->fakeProvider();

        $this->get('/auth/callback?state=anything&code=authorization-code')->assertForbidden();

        $this->assertGuest();
        Http::assertNothingSent();
    }

    public function test_a_rejected_authorization_code_signs_nobody_in(): void
    {
        Http::fake([
            self::BASE_URL.'/oauth/token' => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        $this->completeCallback()->assertStatus(502);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('identity_bindings', 0);
    }

    public function test_an_unusable_identity_response_signs_nobody_in(): void
    {
        Http::fake([
            self::BASE_URL.'/oauth/token' => Http::response(['access_token' => 'access-token']),
            // No subject. Without one there is nothing to bind to, and an email address is
            // not a substitute.
            self::BASE_URL.'/api/oauth/user' => Http::response(['name' => 'Nobody', 'email' => 'nobody@example.test']),
        ]);

        $this->completeCallback()->assertStatus(502);

        $this->assertGuest();
        $this->assertDatabaseCount('identity_bindings', 0);
    }

    public function test_a_replayed_callback_is_refused(): void
    {
        $this->fakeProvider();

        $this->completeCallback()->assertRedirect(route('dashboard'));

        // The same authorization code and state, a second time. The state was consumed out
        // of the session by the first request, so there is nothing left to compare against.
        $this->get('/auth/callback?state=expected-state&code=authorization-code')->assertForbidden();

        $this->assertDatabaseCount('users', 1);
        Http::assertSentCount(2);
    }

    public function test_a_disabled_account_is_refused(): void
    {
        $user = User::factory()->create(['disabled_at' => now()]);
        IdentityBinding::create([
            'user_id' => $user->getKey(),
            'issuer' => self::ISSUER,
            'subject' => self::SUBJECT,
            'last_seen_at' => now()->subDay(),
        ]);

        $this->fakeProvider();

        $this->completeCallback()->assertRedirect(self::BASE_URL.'/applications?access_denied=1');

        $this->assertGuest();
        $this->assertDatabaseHas('auth_audit_log', [
            'event' => AuthAuditLog::EVENT_LOGIN_FAILED,
            'auth_method' => 'oauth',
            'reason' => 'Account disabled',
        ]);

        // Nothing about the refused sign-in is left in the visitor's session.
        $this->assertNull(session(ProviderApplications::SESSION_KEY));
    }

    // ------------------------------------------------------------------ signing out

    /** @return array<string, array{array<string, string>}> */
    public static function browserSignOutRequests(): array
    {
        return [
            'HTML form' => [[]],
            'XHTML preferred with HTML accepted' => [[
                'Accept' => 'application/xhtml+xml,text/html;q=0.9',
                'Sec-Fetch-Mode' => 'navigate',
                'Sec-Fetch-Dest' => 'document',
            ]],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('browserSignOutRequests')]
    public function test_signing_out_ends_the_session_at_the_provider_too(array $headers): void
    {
        $user = User::factory()->create();

        // Ending only the local session leaves the provider still recognising this person,
        // so the next protected page hands them straight back with no prompt.
        $destination = self::BASE_URL.'/oauth/end-session?client_id=esign-client'
            .'&post_logout_redirect_uri='.urlencode(url('/'));
        $response = $this->actingAs($user)->post('/auth/logout', [], $headers);

        $response->assertOk()
            ->assertHeaderMissing('Location')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('<meta http-equiv="refresh" content="0;url='.e($destination).'">', false)
            ->assertSee('href="'.e($destination).'"', false);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $this->assertGuest();
        $this->assertDatabaseHas('auth_audit_log', [
            'event' => AuthAuditLog::EVENT_LOGGED_OUT,
            'user_id' => $user->getKey(),
        ]);
    }

    public function test_an_expired_local_session_still_hands_sign_out_to_the_provider(): void
    {
        $this->post('/auth/logout')->assertOk()->assertSee('0;url='.self::BASE_URL.'/oauth/end-session?client_id=esign-client'
            .'&post_logout_redirect_uri='.urlencode(url('/')));

        $this->assertGuest();
    }

    public function test_json_sign_out_keeps_the_provider_redirect(): void
    {
        $this->actingAs(User::factory()->create())->postJson('/auth/logout')
            ->assertRedirect(self::BASE_URL.'/oauth/end-session?client_id=esign-client'
                .'&post_logout_redirect_uri='.urlencode(url('/')));

        $this->assertGuest();
    }

    public function test_sign_out_works_with_same_origin_form_targets_only(): void
    {
        $page = $this->actingAs(User::factory()->create())->get('/dashboard');
        $page->assertOk()->assertSee('action="'.route('logout').'"', false);

        $policy = (string) $page->headers->get('Content-Security-Policy');
        $this->assertSame(["'self'"], $this->cspDirective($policy, 'form-action'));
        $this->assertStringNotContainsString(self::BASE_URL, $policy);

        // A form redirect would still be subject to the submitting page's form-action.
        $this->post('/auth/logout')->assertOk()->assertHeaderMissing('Location')
            ->assertSee('0;url='.self::BASE_URL.'/oauth/end-session?');
        $this->assertGuest();
    }

    public function test_a_provider_url_that_is_not_a_plain_origin_is_never_spliced_into_the_policy(): void
    {
        config(['bherila-auth.oauth_client.base_url' => "https://identity.example.test;script-src 'unsafe-inline'"]);

        $policy = (string) $this->get('/login')->headers->get('Content-Security-Policy');

        $this->assertSame(["'self'"], $this->cspDirective($policy, 'form-action'));
        $this->assertSame(["'self'"], $this->cspDirective($policy, 'script-src'));
    }

    /**
     * The sources of one directive of an emitted policy.
     *
     * @return list<string>
     */
    private function cspDirective(string $policy, string $name): array
    {
        foreach (explode(';', $policy) as $directive) {
            $tokens = preg_split('/\s+/', trim($directive), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            if (($tokens[0] ?? null) === $name) {
                return array_values(array_slice($tokens, 1));
            }
        }

        return [];
    }

    // ------------------------------------------------------------------ the other mode is absent

    public function test_the_standalone_password_endpoints_do_not_exist(): void
    {
        // Not disabled, not guarded — absent. There is no local credential to submit.
        $this->post('/logout')->assertNotFound();
        $this->post('/login', ['email' => 'someone@example.test', 'password' => 'password'])
            ->assertMethodNotAllowed();
    }

    /**
     * Nothing in SSO mode can use a local password, so `config/bherila-auth.php` disables
     * the package's password-reset, change-password, two-factor, and passkey route families
     * along with it. Not disabled, not guarded — absent.
     */
    public function test_the_local_auth_route_families_do_not_exist(): void
    {
        $this->postJson('/api/auth/forgot-password', ['email' => 'someone@example.test'])
            ->assertNotFound();
        $this->postJson('/api/auth/reset-password', [])->assertNotFound();
        $this->post('/api/change-password')->assertNotFound();
        $this->postJson('/api/auth/confirm-password', [])->assertNotFound();
        $this->postJson('/api/auth/two-factor/verify', [])->assertNotFound();
        $this->postJson('/api/auth/two-factor/resend', [])->assertNotFound();
        $this->getJson('/api/passkeys')->assertNotFound();
        $this->postJson('/api/passkeys/register/options', [])->assertNotFound();
        $this->postJson('/api/passkeys/auth/options', [])->assertNotFound();
    }

    public function test_explicitly_unverified_identity_is_refused_before_provisioning(): void
    {
        $this->fakeProvider(['email_verified' => false]);

        $this->completeCallback()->assertRedirect(self::BASE_URL.'/applications?access_denied=1');

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('identity_bindings', 0);
        $this->assertDatabaseHas('auth_audit_log', [
            'event' => AuthAuditLog::EVENT_LOGIN_FAILED,
            'succeeded' => false,
            'user_id' => null,
            'email' => null,
        ]);
    }

    public function test_unverified_identity_cannot_refresh_an_existing_binding(): void
    {
        $user = User::factory()->create(['name' => 'Preserved Operator', 'email' => 'preserved@example.test']);
        IdentityBinding::create([
            'user_id' => $user->getKey(), 'issuer' => self::ISSUER,
            'subject' => self::SUBJECT, 'last_seen_at' => null,
        ]);
        $this->fakeProvider(['email_verified' => false]);

        $this->completeCallback()->assertRedirect(self::BASE_URL.'/applications?access_denied=1');

        $this->assertGuest();
        $this->assertSame('Preserved Operator', $user->fresh()->name);
        $this->assertSame('preserved@example.test', $user->fresh()->email);
        $this->assertNull($user->identityBindings()->sole()->last_seen_at);
    }

    public function test_verified_identity_is_admitted_and_missing_claim_remains_compatible(): void
    {
        $this->fakeProvider(['email_verified' => true]);
        $this->completeCallback()->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
    }

    public function test_required_proof_refuses_an_identity_without_the_claim_before_provisioning(): void
    {
        config(['bherila-auth.oauth_login.require_verified_email' => true]);
        $this->fakeProvider();

        $this->completeCallback()->assertRedirect(self::BASE_URL.'/applications?access_denied=1');

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('identity_bindings', 0);
        $this->assertDatabaseHas('auth_audit_log', [
            'event' => AuthAuditLog::EVENT_LOGIN_FAILED,
            'succeeded' => false,
            'user_id' => null,
            'email' => null,
        ]);
    }

    public function test_required_proof_refuses_a_loosely_spelled_claim(): void
    {
        config(['bherila-auth.oauth_login.require_verified_email' => true]);
        $this->fakeProvider(['email_verified' => 'true']);

        $this->completeCallback()->assertRedirect(self::BASE_URL.'/applications?access_denied=1');

        $this->assertGuest();
        $this->assertDatabaseCount('identity_bindings', 0);
    }

    public function test_required_proof_admits_a_native_true_claim(): void
    {
        config(['bherila-auth.oauth_login.require_verified_email' => true]);
        $this->fakeProvider(['email_verified' => true]);

        $this->completeCallback()->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
    }

    public function test_without_required_proof_a_missing_claim_is_still_admitted(): void
    {
        $this->assertFalse((bool) config('bherila-auth.oauth_login.require_verified_email'));
        $this->fakeProvider();

        $this->completeCallback()->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param  array<string, mixed>  $identity  Overrides for the provider's identity response.
     */
    private function fakeProvider(array $identity = []): void
    {
        Http::fake([
            self::BASE_URL.'/oauth/token' => Http::response(['access_token' => 'access-token']),
            self::BASE_URL.'/api/oauth/user' => Http::response([
                'sub' => self::SUBJECT,
                'name' => 'Synthetic Operator',
                'email' => 'synthetic@example.test',
                ...$identity,
            ]),
        ]);
    }

    private function completeCallback(): TestResponse
    {
        return $this->withSession([
            'oauth.login.state' => 'expected-state',
            'oauth.login.code_verifier' => 'expected-verifier',
        ])->get('/auth/callback?state=expected-state&code=authorization-code');
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Signing\Sessions\InvitationIssuer;
use App\Domain\Signing\Sessions\Models\SigningOtpChallenge;
use App\Domain\Signing\Sessions\Models\SigningSession;
use App\Domain\Signing\Sessions\OtpChallenges;
use App\Domain\Signing\Sessions\OtpFlow;
use App\Domain\Signing\Sessions\OtpPurpose;
use App\Domain\Signing\Sessions\SigningCookie;
use App\Domain\Signing\Sessions\SigningSessionManager;
use App\Domain\Signing\Sessions\SigningToken;
use App\Domain\Signing\Sessions\SigningVerification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use LogicException;
use RuntimeException;
use Tests\Support\GuestSigningScenario;
use Tests\Support\InteractsWithSigningSession;
use Tests\Support\ReadsMailedOtpCodes;
use Tests\TestCase;

/**
 * The optional mailbox code.
 *
 * What it is worth is stated honestly in `App\Domain\Signing\Sessions\OtpChallenges`:
 * continued access to the same mailbox the link went to, which is a second check on one
 * factor and not a second factor. What it is *for* is the forwarded invitation, and the first
 * test here is exactly that case — the link alone stops being enough.
 */
class GuestSigningOtpTest extends TestCase
{
    use InteractsWithSigningSession;
    use ReadsMailedOtpCodes;
    use RefreshDatabase;

    public function test_no_code_is_asked_for_when_the_deployment_does_not_require_one(): void
    {
        config()->set('esign.signing.require_otp', false);

        $scenario = GuestSigningScenario::sent();
        $this->startSigningSession($scenario);

        $this->assertSame(0, SigningOtpChallenge::query()->count());
        $this->assertSame(
            SigningVerification::Link,
            SigningSession::query()->firstOrFail()->verification_method,
        );
    }

    public function test_the_first_submission_mails_a_code_instead_of_starting_a_session(): void
    {
        config()->set('esign.signing.require_otp', true);

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();

        $response = $this->post(
            GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued)),
        );

        $response->assertOk();
        $response->assertSee('code');
        $response->assertCookieMissing(SigningCookie::NAME);

        $this->assertSame(0, SigningSession::query()->count());
        $this->assertNull($issued->invitation->refresh()->consumed_at, 'The credential is not spent yet.');

        $mail = OutboundMail::query()->where('kind', MailKind::Otp->value)->firstOrFail();
        $this->assertSame($scenario->recipient()->email, $mail->to_email);
    }

    public function test_the_right_code_starts_a_session_recorded_as_link_plus_otp(): void
    {
        config()->set('esign.signing.require_otp', true);

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $url = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued));

        $this->keepOtpFlow($this->post($url))->assertOk();

        $response = $this->post($url, ['code' => $this->mailedCode()]);

        $response->assertRedirect(GuestSigningScenario::sessionUrl($scenario->envelope));

        $session = SigningSession::query()->firstOrFail();
        $this->assertSame(SigningVerification::LinkOtp, $session->verification_method);
        $this->assertNotNull($issued->invitation->refresh()->consumed_at);
    }

    /**
     * The verification is evidence a reviewer can find: the audit row names the channel and the
     * code record, and the session it admitted cites the same record (issue #166).
     */
    public function test_a_verified_code_is_recorded_with_its_channel_and_cited_by_the_session(): void
    {
        config()->set('esign.signing.require_otp', true);

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $url = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued));

        $this->keepOtpFlow($this->post($url))->assertOk();
        $this->post($url, ['code' => $this->mailedCode()])->assertRedirect();

        $challenge = SigningOtpChallenge::query()->firstOrFail();
        $event = AuditEvent::query()->where('action', 'signing.otp.verified')->firstOrFail();

        $this->assertSame('email', $event->payload['channel'] ?? null);
        $this->assertSame($challenge->public_id, $event->payload['otp_challenge'] ?? null);
        $this->assertSame($scenario->envelope->public_id, $event->payload['envelope'] ?? null);

        $this->assertSame($challenge->public_id, SigningSession::query()->firstOrFail()->otp_challenge_ref);

        $started = AuditEvent::query()->where('action', 'signing.session.started')->firstOrFail();
        $this->assertSame($challenge->public_id, $started->payload['otp_challenge'] ?? null);
    }

    public function test_a_wrong_code_is_refused_and_costs_an_attempt(): void
    {
        config()->set('esign.signing.require_otp', true);

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $url = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued));

        $this->keepOtpFlow($this->post($url))->assertOk();
        $this->post($url, ['code' => $this->wrongCode()])->assertStatus(422);

        $this->assertSame(1, SigningOtpChallenge::query()->firstOrFail()->attempts);
        $this->assertSame(0, SigningSession::query()->count());
    }

    public function test_the_challenge_is_burned_once_the_attempt_ceiling_is_reached(): void
    {
        config()->set('esign.signing.require_otp', true);
        config()->set('esign.signing.otp.max_attempts', 2);

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $url = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued));

        $this->keepOtpFlow($this->post($url))->assertOk();
        $code = $this->mailedCode();

        $this->post($url, ['code' => $this->wrongCode()])->assertStatus(422);
        $this->post($url, ['code' => $this->wrongCode()])->assertStatus(422);

        $this->assertNotNull(SigningOtpChallenge::query()->firstOrFail()->burned_at);

        // Even the correct code no longer works: the challenge is gone, not merely paused.
        $this->post($url, ['code' => $code])->assertStatus(422);
        $this->assertSame(0, SigningSession::query()->count());

        AuditEvent::query()->where('action', 'signing.otp.exhausted')->firstOrFail();
    }

    /**
     * The code belongs to the browser that asked for it. Somebody else who learns it — read over
     * a shoulder, or from a forwarded message — cannot spend it from their own browser, and
     * trying costs the person who asked nothing.
     */
    public function test_a_code_entered_in_another_browser_is_refused_and_costs_the_asker_nothing(): void
    {
        config()->set('esign.signing.require_otp', true);

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $url = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued));

        $asked = $this->keepOtpFlow($this->post($url))->assertOk();
        $code = $this->mailedCode();

        $this->inAnotherBrowser()->post($url, ['code' => $code])->assertStatus(422);

        $challenge = SigningOtpChallenge::query()->sole();
        $this->assertSame(0, $challenge->attempts);
        $this->assertNull($challenge->verified_at);
        $this->assertSame(0, SigningSession::query()->count());

        // The browser that asked can still use it.
        $this->keepOtpFlow($asked);
        $this->post($url, ['code' => $code])->assertRedirect(GuestSigningScenario::sessionUrl($scenario->envelope));
        $this->assertSame($challenge->public_id, SigningSession::query()->sole()->otp_challenge_ref);
    }

    /**
     * The request that accepted the code died before the session existed. The same browser,
     * pressing Continue on the same link again, is the same attempt and is not asked for a
     * second code; another browser holding the same link is not that attempt and is.
     */
    public function test_only_a_retry_from_the_same_browser_relies_on_a_code_it_already_entered(): void
    {
        config()->set('esign.signing.require_otp', true);

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $url = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued));

        $asked = $this->keepOtpFlow($this->post($url))->assertOk();

        $failed = false;
        SigningSession::creating(function () use (&$failed): void {
            if (! $failed) {
                $failed = true;

                throw new RuntimeException('Synthetic failure after the code was accepted.');
            }
        });

        $this->post($url, ['code' => $this->mailedCode()])->assertStatus(500);
        $this->assertTrue($failed);
        $this->assertSame(0, SigningSession::query()->count());

        $challenge = SigningOtpChallenge::query()->whereNotNull('verified_at')->sole();
        $this->assertNull($issued->invitation->refresh()->consumed_at, 'The failed request spent nothing.');

        // Another browser with the same link is asked for its own code.
        $other = $this->inAnotherBrowser()->post($url);
        $other->assertOk();
        $other->assertSee('code');
        $this->assertSame(0, SigningSession::query()->count());
        $this->assertSame(2, SigningOtpChallenge::query()->count());

        // The browser that entered the code continues without a second one.
        $this->inAnotherBrowser()->keepOtpFlow($asked);
        $this->post($url)->assertRedirect(GuestSigningScenario::sessionUrl($scenario->envelope));

        $session = SigningSession::query()->sole();
        $this->assertSame(SigningVerification::LinkOtp, $session->verification_method);
        $this->assertSame($challenge->public_id, $session->otp_challenge_ref);
    }

    /**
     * A newer link is a new attempt even in the browser that verified the last one. Before the
     * binding, a resent or forwarded link opened within the code's lifetime started a session
     * on a verification somebody else made.
     */
    public function test_a_newer_link_does_not_inherit_a_verification_even_in_the_same_browser(): void
    {
        config()->set('esign.signing.require_otp', true);

        $scenario = GuestSigningScenario::sent();
        $first = $scenario->invite();
        $firstUrl = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($first));

        $this->keepOtpFlow($this->post($firstUrl))->assertOk();
        $this->post($firstUrl, ['code' => $this->mailedCode()])->assertRedirect();
        $this->assertSame(1, SigningSession::query()->count());

        $second = $scenario->invite();
        $secondUrl = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($second));

        $sameBrowser = $this->post($secondUrl);
        $sameBrowser->assertOk();
        $sameBrowser->assertCookieMissing(SigningCookie::NAME);

        $otherBrowser = $this->inAnotherBrowser()->post($secondUrl);
        $otherBrowser->assertOk();
        $otherBrowser->assertCookieMissing(SigningCookie::NAME);

        $this->assertSame(1, SigningSession::query()->count());
        $this->assertNull($second->invitation->refresh()->consumed_at);
    }

    /**
     * The session manager will not write a `link+otp` session that names no code, nor a `link`
     * session that names one. Every caller checks a code first, so this is a guard against a
     * caller that forgets, and it stops before the invitation is spent.
     */
    public function test_a_session_never_claims_a_code_it_does_not_cite(): void
    {
        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $sessions = $this->app->make(SigningSessionManager::class);
        $invitations = $this->app->make(InvitationIssuer::class);

        try {
            $sessions->start($issued->invitation, Request::create('/sign'), SigningVerification::LinkOtp, $invitations);
            $this->fail('A link+otp session without its code must not start.');
        } catch (LogicException) {
            // Refused.
        }

        $this->assertSame(0, SigningSession::query()->count());
        $this->assertNull($issued->invitation->refresh()->consumed_at);

        $flow = new OtpFlow(SigningToken::generate(), $issued->invitation->getKey());
        $unverified = $this->app->make(OtpChallenges::class)->issue(
            $scenario->recipient(), $scenario->envelope, OtpPurpose::SessionStart, Request::create('/sign'), $flow,
        );

        try {
            $sessions->start($issued->invitation, Request::create('/sign'), SigningVerification::LinkOtp, $invitations, otpChallenge: $unverified);
            $this->fail('A code that was never answered admits nobody.');
        } catch (LogicException) {
            // Refused.
        }

        try {
            $sessions->start($issued->invitation, Request::create('/sign'), SigningVerification::Link, $invitations, otpChallenge: $unverified);
            $this->fail('A link session must not cite a code.');
        } catch (LogicException) {
            // Refused.
        }

        $this->assertSame(0, SigningSession::query()->count());
        $this->assertNull($issued->invitation->refresh()->consumed_at);
    }

    public function test_an_expired_code_is_refused(): void
    {
        config()->set('esign.signing.require_otp', true);
        config()->set('esign.signing.otp.ttl_minutes', 10);

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $url = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued));

        $this->keepOtpFlow($this->post($url))->assertOk();
        $code = $this->mailedCode();

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(11));

        try {
            $this->post($url, ['code' => $code])->assertStatus(422);
            $this->assertSame(0, SigningSession::query()->count());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_asking_for_another_code_burns_the_previous_one(): void
    {
        config()->set('esign.signing.require_otp', true);

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $url = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued));

        $this->keepOtpFlow($this->post($url))->assertOk();
        $first = $this->mailedCode();

        $this->keepOtpFlow($this->post($url))->assertOk();

        $this->assertSame(2, SigningOtpChallenge::query()->count());
        $this->post($url, ['code' => $first])->assertStatus(422);
    }

    public function test_issuance_is_rate_limited_per_destination_address(): void
    {
        config()->set('esign.signing.require_otp', true);
        config()->set('esign.signing.otp.per_address_per_hour', 2);
        config()->set('esign.signing.otp.per_ip_per_hour', 100);

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $url = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued));

        $this->keepOtpFlow($this->post($url))->assertOk();
        $this->keepOtpFlow($this->post($url))->assertOk();

        $response = $this->post($url);
        $response->assertStatus(429);
        $response->assertHeader('Retry-After');

        $this->assertSame(2, OutboundMail::query()->where('kind', MailKind::Otp->value)->count());
    }

    public function test_issuance_is_rate_limited_per_client_address(): void
    {
        config()->set('esign.signing.require_otp', true);
        config()->set('esign.signing.otp.per_address_per_hour', 100);
        config()->set('esign.signing.otp.per_ip_per_hour', 1);

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $url = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued));

        $this->keepOtpFlow($this->post($url))->assertOk();
        $this->post($url)->assertStatus(429);
    }

    public function test_the_code_never_reaches_the_audit_trail(): void
    {
        config()->set('esign.signing.require_otp', true);

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();

        $this->post(
            GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued)),
        )->assertOk();

        $code = $this->mailedCode();
        $events = AuditEvent::query()->get()->map(
            static fn (AuditEvent $event): string => json_encode($event->payload, JSON_THROW_ON_ERROR),
        )->implode(' ');

        $this->assertStringNotContainsString($code, $events);
    }

    public function test_an_envelope_setting_overrides_the_deployment_default(): void
    {
        config()->set('esign.signing.require_otp', false);

        $scenario = GuestSigningScenario::sent();
        $scenario->envelope->forceFill(['require_otp' => true])->save();

        $issued = $scenario->invite();

        $this->post(
            GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued)),
        )->assertOk();

        $this->assertSame(1, SigningOtpChallenge::query()->count());
    }

    public function test_a_workspace_setting_applies_when_the_envelope_says_nothing(): void
    {
        config()->set('esign.signing.require_otp', false);

        $scenario = GuestSigningScenario::sent();
        $scenario->signing->workspace->forceFill(['require_otp' => true])->save();

        $issued = $scenario->invite();

        $this->post(
            GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued)),
        )->assertOk();

        $this->assertSame(1, SigningOtpChallenge::query()->count());
    }

    /**
     * The code as it was mailed.
     *
     * Read from the outbox row, which is where a live code genuinely is until the row is
     * pruned — the transactional outbox renders from a persisted context. The class docblock
     * on `OtpChallenges` and docs/signing/guest-access.md both say so plainly rather than
     * implying the code is a secret from the operator.
     */
    private function mailedCode(): string
    {
        return $this->mailedOtpCode();
    }

    /** A code of the right shape that is certainly not the one that was sent. */
    private function wrongCode(): string
    {
        return $this->mailedCode() === '000000' ? '111111' : '000000';
    }
}

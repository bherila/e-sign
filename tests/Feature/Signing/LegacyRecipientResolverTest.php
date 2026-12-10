<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Domain\Delivery\Events\RecipientContactCorrector;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Sessions\Models\RecipientInvitation;
use App\Domain\Signing\Sessions\Models\SigningOtpChallenge;
use App\Domain\Signing\Sessions\Models\SigningSession;
use App\Domain\Signing\Sessions\OtpFlowCookie;
use App\Domain\Signing\Sessions\OtpPurpose;
use App\Domain\Signing\Sessions\SigningVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GuestSigningScenario;
use Tests\Support\InteractsWithSigningSession;
use Tests\Support\ReadsMailedOtpCodes;
use Tests\TestCase;

/**
 * `/signing/{recipientPublicId}` — the compatibility URL, and the only way a bare recipient
 * identifier ever leads to signing.
 *
 * docs/HANDOFF.md section 8 refuses possession of an identifier as authorization and names
 * the one acceptable substitute: "A legacy `/signing/{recipientId}` resolver can require
 * mailbox verification." Everything here is about holding that line — the identifier reaches
 * a form and nothing more, and the responses are the same whether the stated address is right
 * or wrong.
 */
class LegacyRecipientResolverTest extends TestCase
{
    use InteractsWithSigningSession;
    use ReadsMailedOtpCodes;
    use RefreshDatabase;

    public function test_the_identifier_reaches_a_form_that_reveals_nothing(): void
    {
        $scenario = GuestSigningScenario::sent();
        $recipient = $scenario->recipient();

        $response = $this->get('/signing/'.$recipient->public_id);

        $response->assertOk();
        $response->assertSee('Confirm your email address');

        // Anybody holding the identifier can reach this page, so it must not say who is
        // contracting with whom, or what about.
        $response->assertDontSee($scenario->envelope->title);
        $response->assertDontSee($recipient->name);
        $response->assertDontSee($recipient->email);
        $response->assertDontSee($scenario->signing->workspace->name);
    }

    public function test_the_right_address_gets_a_code(): void
    {
        $scenario = GuestSigningScenario::sent();
        $recipient = $scenario->recipient();

        $response = $this->post('/signing/'.$recipient->public_id, ['email' => $recipient->email]);

        $response->assertOk();
        $response->assertSee('If that address matches');
        $response->assertDontSee($recipient->email);

        $challenge = SigningOtpChallenge::query()->firstOrFail();
        $this->assertSame(OtpPurpose::LegacyResolve, $challenge->purpose);
        $this->assertSame(1, OutboundMail::query()->where('kind', MailKind::Otp->value)->count());
    }

    public function test_a_wrong_address_produces_the_same_page_and_no_code(): void
    {
        $scenario = GuestSigningScenario::sent();
        $recipient = $scenario->recipient();

        $right = $this->post('/signing/'.$recipient->public_id, ['email' => $recipient->email]);
        $wrong = $this->post('/signing/'.$recipient->public_id, ['email' => 'someone.else@example.test']);

        $right->assertOk();
        $wrong->assertOk();
        $this->assertSame($right->getContent(), $wrong->getContent());

        // Both bind the browser, so a cookie in the headers says no more than the page does.
        $right->assertCookie(OtpFlowCookie::NAME);
        $wrong->assertCookie(OtpFlowCookie::NAME);

        // Only one code went out, and it went to the address on file.
        $this->assertSame(1, OutboundMail::query()->where('kind', MailKind::Otp->value)->count());
        $this->assertSame(
            $recipient->email,
            OutboundMail::query()->where('kind', MailKind::Otp->value)->firstOrFail()->to_email,
        );
    }

    public function test_the_address_comparison_is_case_insensitive(): void
    {
        $scenario = GuestSigningScenario::sent();
        $recipient = $scenario->recipient();

        $this->post('/signing/'.$recipient->public_id, ['email' => strtoupper($recipient->email)])
            ->assertOk();

        $this->assertSame(1, SigningOtpChallenge::query()->count());
    }

    public function test_the_right_code_mints_a_fresh_invitation_and_a_session(): void
    {
        $scenario = GuestSigningScenario::sent();
        $recipient = $scenario->recipient();

        $this->keepOtpFlow($this->post('/signing/'.$recipient->public_id, ['email' => $recipient->email]))->assertOk();

        $response = $this->post('/signing/'.$recipient->public_id.'/verify', [
            'code' => $this->mailedCode(),
        ]);

        $response->assertRedirect(GuestSigningScenario::sessionUrl($scenario->envelope));

        $session = SigningSession::query()->firstOrFail();
        $this->assertSame(SigningVerification::LinkOtp, $session->verification_method);
        $this->assertNotNull($session->invitation_id, 'The credential chain stays readable.');

        // The invitation exists and is already spent: it was minted and exchanged inside the
        // one request, so the plaintext never reached a page, a redirect, or a log.
        $invitation = RecipientInvitation::query()->findOrFail($session->invitation_id);
        $this->assertNotNull($invitation->consumed_at);

        // And the guest can actually sign from here.
        $cookie = $this->signingCookieValue($response);
        $this->asSigner($cookie)
            ->get(GuestSigningScenario::sessionUrl($scenario->envelope))
            ->assertOk()
            ->assertSee($scenario->envelope->title);
    }

    /**
     * The code is only good in the browser that asked for it. Somebody who learns it some other
     * way gets the same refusal as a wrong code, and spends none of the asker's attempts.
     */
    public function test_a_code_entered_in_another_browser_is_refused(): void
    {
        $scenario = GuestSigningScenario::sent();
        $recipient = $scenario->recipient();

        $asked = $this->keepOtpFlow($this->post('/signing/'.$recipient->public_id, ['email' => $recipient->email]));
        $asked->assertOk();
        $code = $this->mailedCode();

        $elsewhere = $this->inAnotherBrowser()->post('/signing/'.$recipient->public_id.'/verify', ['code' => $code]);
        $elsewhere->assertStatus(422);
        $this->assertSame(0, SigningSession::query()->count());
        $this->assertSame(0, SigningOtpChallenge::query()->sole()->attempts);

        $this->keepOtpFlow($asked);
        $this->post('/signing/'.$recipient->public_id.'/verify', ['code' => $code])
            ->assertRedirect(GuestSigningScenario::sessionUrl($scenario->envelope));
    }

    public function test_a_wrong_code_and_a_code_that_was_never_issued_look_identical(): void
    {
        $scenario = GuestSigningScenario::sent();
        $recipient = $scenario->recipient();

        // No code was ever requested for this recipient.
        $never = $this->post('/signing/'.$recipient->public_id.'/verify', ['code' => '123456']);

        $this->keepOtpFlow($this->post('/signing/'.$recipient->public_id, ['email' => $recipient->email]))->assertOk();
        $wrong = $this->post('/signing/'.$recipient->public_id.'/verify', [
            'code' => $this->mailedCode() === '000000' ? '111111' : '000000',
        ]);

        $never->assertStatus(422);
        $wrong->assertStatus(422);
        $this->assertSame($never->getContent(), $wrong->getContent());
        $this->assertSame(0, SigningSession::query()->count());
    }

    /**
     * The sender corrects the address after the code was checked but before the session
     * exists. The code proved the old mailbox, which is no longer this recipient's, so no
     * session may come of it: the correction burns the code and this request sees that under
     * the same locks the correction takes.
     */
    public function test_a_code_answered_from_an_address_corrected_mid_request_starts_no_session(): void
    {
        $scenario = GuestSigningScenario::sent();
        $recipient = $scenario->recipient();

        $this->keepOtpFlow($this->post('/signing/'.$recipient->public_id, ['email' => $recipient->email]))->assertOk();
        $code = $this->mailedCode();

        $corrected = false;
        // The verified challenge is read back once the code is consumed, before the session.
        SigningOtpChallenge::retrieved(function (SigningOtpChallenge $challenge) use ($recipient, &$corrected): void {
            if ($corrected || $challenge->verified_at === null) {
                return;
            }
            $corrected = true;
            app(RecipientContactCorrector::class)->correct(
                $recipient->fresh(), $recipient->name, 'corrected.signer@example.test', AuditActor::system('tests'),
            );
        });

        $response = $this->post('/signing/'.$recipient->public_id.'/verify', ['code' => $code]);

        $this->assertTrue($corrected, 'The correction ran between the code check and the session.');
        $response->assertStatus(422);
        $this->assertSame(0, SigningSession::query()->count());
        $this->assertSame(0, RecipientInvitation::query()
            ->where('recipient_id', $recipient->getKey())
            ->whereNotNull('consumed_at')
            ->count());
    }

    /**
     * The sender corrects the address after this request matched the old one but before the
     * code goes out. Sent anyway, the code would reach the old mailbox unburned, since the
     * correction's sweep ran before it existed.
     */
    public function test_no_code_goes_to_an_address_corrected_mid_request(): void
    {
        $scenario = GuestSigningScenario::sent();
        $recipient = $scenario->recipient();
        $oldAddress = $recipient->email;

        // The first envelope read is the unlocked signability check, after the address matched.
        $corrected = false;
        Envelope::retrieved(function () use ($recipient, &$corrected): void {
            if ($corrected) {
                return;
            }
            $corrected = true;
            app(RecipientContactCorrector::class)->correct(
                $recipient->fresh(), $recipient->name, 'corrected.signer@example.test', AuditActor::system('tests'),
            );
        });

        $this->post('/signing/'.$recipient->public_id, ['email' => $oldAddress])->assertOk();

        $this->assertTrue($corrected, 'The correction ran between the address check and the code.');
        $this->assertSame(0, SigningOtpChallenge::query()->count());
        $this->assertSame(0, OutboundMail::query()
            ->where('kind', MailKind::Otp->value)
            ->where('to_email', $oldAddress)
            ->count());
    }

    public function test_a_code_issued_for_the_legacy_flow_cannot_start_a_link_session(): void
    {
        config()->set('esign.signing.require_otp', true);

        $scenario = GuestSigningScenario::sent();
        $recipient = $scenario->recipient();

        $this->keepOtpFlow($this->post('/signing/'.$recipient->public_id, ['email' => $recipient->email]))->assertOk();
        $legacyCode = $this->mailedCode();

        $issued = $scenario->invite();
        $startUrl = GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued));

        // The legacy code stands in for a credential the caller does not have; the
        // session-start code is an extra check on top of one they do. Interchangeable codes
        // would make the weaker of the two the effective bar for both.
        $this->post($startUrl, ['code' => $legacyCode])->assertStatus(422);
        $this->assertSame(0, SigningSession::query()->count());
    }

    public function test_the_resolver_is_rate_limited_per_client_address(): void
    {
        config()->set('esign.signing.otp.per_ip_per_hour', 2);

        $scenario = GuestSigningScenario::sent();
        $recipient = $scenario->recipient();

        $this->post('/signing/'.$recipient->public_id, ['email' => 'wrong@example.test'])->assertOk();
        $this->post('/signing/'.$recipient->public_id, ['email' => 'wrong@example.test'])->assertOk();

        $response = $this->post('/signing/'.$recipient->public_id, ['email' => 'wrong@example.test']);
        $response->assertStatus(429);
        $response->assertHeader('Retry-After');
    }

    /**
     * docs/security/review-2026-09.md finding G-1.
     *
     * The per-destination-address issuance ceiling can only be reached by an address that
     * matched, so surfacing it as a 429 made this endpoint the address oracle its entire
     * design exists to prevent: post a guessed address until the ceiling, and a 429 means
     * the guess was right while a 200 means it was wrong. The ceiling is still enforced —
     * no challenge, no mail — and the page is the same either way.
     */
    public function test_exhausting_the_per_address_ceiling_does_not_confirm_the_address(): void
    {
        config()->set('esign.signing.otp.per_address_per_hour', 2);
        // High enough that the per-client ceiling, which is reported and should be, is not
        // what either sequence below trips.
        config()->set('esign.signing.otp.per_ip_per_hour', 100);

        $scenario = GuestSigningScenario::sent();
        $recipient = $scenario->recipient();

        $right = $this->probe($recipient->public_id, $recipient->email, 3);
        $wrong = $this->probe($recipient->public_id, 'not.the.signer@example.test', 3);

        $this->assertSame($wrong, $right, 'A correct address must not be distinguishable by status.');
        $this->assertSame([200, 200, 200], $right);

        // The ceiling itself still bites: two codes went out, not three.
        $this->assertSame(2, SigningOtpChallenge::query()->count());
        $this->assertSame(2, OutboundMail::query()->where('kind', MailKind::Otp->value)->count());
    }

    /**
     * @return list<int>
     */
    private function probe(string $recipientPublicId, string $email, int $times): array
    {
        $statuses = [];

        for ($i = 0; $i < $times; $i++) {
            $statuses[] = $this->post('/signing/'.$recipientPublicId, ['email' => $email])->getStatusCode();
        }

        return $statuses;
    }

    public function test_a_recipient_who_cannot_sign_gets_no_code(): void
    {
        $scenario = GuestSigningScenario::sent();
        $later = $scenario->recipient('seller');

        $this->post('/signing/'.$later->public_id, ['email' => $later->email])->assertOk();

        $this->assertSame(0, SigningOtpChallenge::query()->count());
        $this->assertSame(0, OutboundMail::query()->count());
    }

    /**
     * docs/security/review-2026-09.md finding G-3.
     *
     * The form used to be a 200 for a recipient that exists and a router 404 for one that does
     * not, so it answered "is this a recipient?" for free. Now every well-formed identifier gets
     * the same page, built from the URL rather than from a row.
     */
    public function test_an_unknown_identifier_gets_the_same_form_as_a_real_one(): void
    {
        $recipient = GuestSigningScenario::sent()->recipient();
        $unknown = (string) Str::ulid();

        $known = $this->get('/signing/'.$recipient->public_id);
        $nobody = $this->get('/signing/'.$unknown);

        $known->assertOk();
        $nobody->assertOk();
        $this->assertSame(
            (string) $known->getContent(),
            str_replace($unknown, $recipient->public_id, (string) $nobody->getContent()),
        );
    }

    /**
     * G-3, the POST steps: an identifier nobody has is answered exactly as a wrong address and a
     * code that was never issued are, so the oracle the form no longer offers has not moved one
     * step along.
     */
    public function test_an_unknown_identifier_is_answered_as_a_wrong_address_and_a_wrong_code_are(): void
    {
        $recipient = GuestSigningScenario::sent()->recipient();
        $unknown = (string) Str::ulid();

        $wrongAddress = $this->post('/signing/'.$recipient->public_id, ['email' => 'someone.else@example.test']);
        $nobody = $this->post('/signing/'.$unknown, ['email' => 'someone.else@example.test']);

        $wrongAddress->assertOk();
        $nobody->assertOk();
        $nobody->assertCookie(OtpFlowCookie::NAME);
        $this->assertSame(
            (string) $wrongAddress->getContent(),
            str_replace($unknown, $recipient->public_id, (string) $nobody->getContent()),
        );

        $neverIssued = $this->post('/signing/'.$recipient->public_id.'/verify', ['code' => '123456']);
        $nobodyCode = $this->post('/signing/'.$unknown.'/verify', ['code' => '123456']);

        $neverIssued->assertStatus(422);
        $nobodyCode->assertStatus(422);
        $this->assertSame(
            (string) $neverIssued->getContent(),
            str_replace($unknown, $recipient->public_id, (string) $nobodyCode->getContent()),
        );

        $this->assertSame(0, SigningOtpChallenge::query()->count());
        $this->assertSame(0, SigningSession::query()->count());
    }

    /**
     * G-3: the form is limited per client address. Under the ceiling it renders; over it, a 429
     * with Retry-After — for a real identifier and an unknown one alike, since they share the
     * client's budget.
     */
    public function test_the_form_is_rate_limited_per_client_address(): void
    {
        config()->set('esign.signing.legacy_show_per_ip_per_hour', 2);

        $recipient = GuestSigningScenario::sent()->recipient();

        $this->get('/signing/'.$recipient->public_id)->assertOk()->assertSee('Confirm your email address');
        $this->get('/signing/'.Str::ulid())->assertOk();

        $refused = $this->get('/signing/'.$recipient->public_id);
        $refused->assertStatus(429);
        $refused->assertHeader('Retry-After');

        $this->get('/signing/'.Str::ulid())->assertStatus(429);

        // Another client is unaffected.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->get('/signing/'.$recipient->public_id)
            ->assertOk();
    }

    /** G-3: an unknown identifier spends the same per-client budgets as a known one. */
    public function test_probing_unknown_identifiers_through_the_post_steps_is_rate_limited(): void
    {
        config()->set('esign.signing.otp.per_ip_per_hour', 1);
        config()->set('esign.signing.otp.verify_per_ip_per_hour', 1);

        $this->post('/signing/'.Str::ulid(), ['email' => 'someone@example.test'])->assertOk();
        $this->post('/signing/'.Str::ulid(), ['email' => 'someone@example.test'])->assertStatus(429);

        $this->post('/signing/'.Str::ulid().'/verify', ['code' => '123456'])->assertStatus(422);
        $this->post('/signing/'.Str::ulid().'/verify', ['code' => '123456'])->assertStatus(429);
    }

    private function mailedCode(): string
    {
        return $this->mailedOtpCode();
    }
}

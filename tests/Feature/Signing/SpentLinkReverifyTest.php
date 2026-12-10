<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Domain\Delivery\Events\InvitationResender;
use App\Domain\Delivery\Events\RecipientContactCorrector;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\Jobs\SendSpentLinkCode;
use App\Domain\Signing\Sessions\Models\RecipientInvitation;
use App\Domain\Signing\Sessions\Models\SigningOtpChallenge;
use App\Domain\Signing\Sessions\Models\SigningSession;
use App\Domain\Signing\Sessions\OtpFlowCookie;
use App\Domain\Signing\Sessions\OtpPurpose;
use App\Domain\Signing\Sessions\SigningCookie;
use App\Domain\Signing\Sessions\SigningToken;
use App\Domain\Signing\Sessions\SigningVerification;
use App\Domain\Signing\Sessions\SpentLinkReverification;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GuestSigningScenario;
use Tests\Support\InteractsWithSigningSession;
use Tests\Support\ReadsMailedOtpCodes;
use Tests\Support\SigningFixtures;
use Tests\TestCase;

/**
 * "Send me a code" on a refused invitation link: re-verifying the mailbox from a link that was
 * already spent in another browser.
 *
 * The refusal page offers the button for every refused token, and the press is answered the
 * same way whatever the token was — the same page, status, headers and cookies, and the same
 * queued job — so neither the page nor the time it took says which tokens are real. A code goes
 * out only for a spent, unrevoked, unexpired invitation of the active recipient of an envelope
 * still open for signing, to the address on the envelope, bound to the browser that asked and to
 * that link. The right code opens a session the way the compatibility resolver does, and
 * withdraws the spent link.
 */
class SpentLinkReverifyTest extends TestCase
{
    use InteractsWithSigningSession;
    use ReadsMailedOtpCodes;
    use RefreshDatabase;

    private const WRONG_CODE_MESSAGE = 'That code is not correct, or it has expired. Ask for another one.';

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_the_refusal_page_offers_the_same_button_for_every_refused_token(): void
    {
        $pages = [];

        foreach ($this->refusedTokens() as $kind => [$scenario, $token]) {
            $this->inAnotherBrowser();
            $page = $this->get('/sign/'.$scenario->envelope->public_id.'/'.$token);

            $page->assertForbidden();
            $page->assertSee('Send me a code');
            $page->assertSee(
                'action="'.route('signing.reverify.request', ['envelope' => $scenario->envelope->public_id, 'token' => $token]).'"',
                false,
            );
            $pages[$kind] = self::normalized($page);
        }

        $this->assertCount(1, array_unique($pages), 'The refusal page differs between kinds of token.');
    }

    public function test_every_token_gets_the_same_neutral_reply_and_only_a_spent_link_is_mailed(): void
    {
        $tokens = $this->refusedTokens();
        $replies = [];

        foreach ($tokens as $kind => [$scenario, $token]) {
            $this->inAnotherBrowser();
            $replies[$kind] = $this->post(self::codeUrl($scenario, $token));
        }

        foreach ($replies as $reply) {
            $reply->assertOk();
            $reply->assertSee("If this link can still be used, we've sent a code to the address it was sent to.");
            $reply->assertCookie(OtpFlowCookie::NAME);
        }

        $this->assertCount(1, array_unique(array_map(self::normalized(...), $replies)), 'The body differs.');
        $this->assertCount(1, array_unique(array_map(self::headerShape(...), $replies)), 'The headers differ.');
        $this->assertCount(1, array_unique(array_map(self::cookieShape(...), $replies)), 'The cookies differ.');

        // Exactly one code went out: for the spent link, to the address on its envelope.
        $mails = OutboundMail::query()->where('kind', MailKind::Otp->value)->get();
        $this->assertCount(1, $mails);
        $this->assertSame($tokens['spent'][0]->recipient()->email, $mails->first()?->to_email);

        $challenge = SigningOtpChallenge::query()->sole();
        $this->assertSame(OtpPurpose::SpentLinkReverify, $challenge->purpose);
        $this->assertSame((int) $tokens['spent'][2]->getKey(), (int) $challenge->invitation_id);
    }

    public function test_the_press_queues_the_same_job_for_every_token_and_decides_nothing_inline(): void
    {
        $tokens = $this->refusedTokens();

        config()->set('queue.default', 'database');
        Queue::fake();

        foreach ($tokens as [$scenario, $token]) {
            $this->inAnotherBrowser();
            $this->post(self::codeUrl($scenario, $token))->assertOk();
        }

        // One job per press, on the mail queue, whatever the token was; and nothing about the
        // token was decided or written while the caller waited.
        Queue::assertPushedOn('mail', SendSpentLinkCode::class);
        Queue::assertPushed(SendSpentLinkCode::class, count($tokens));
        $this->assertSame(0, SigningOtpChallenge::query()->count());
        $this->assertSame(0, OutboundMail::query()->where('kind', MailKind::Otp->value)->count());
    }

    public function test_without_a_queue_worker_the_decision_still_waits_for_the_response(): void
    {
        [$scenario, $token] = $this->refusedTokens()['spent'];

        config()->set('queue.default', 'sync');
        Bus::fake([SendSpentLinkCode::class]);

        $this->inAnotherBrowser();
        $this->post(self::codeUrl($scenario, $token))->assertOk();

        Bus::assertDispatchedAfterResponse(SendSpentLinkCode::class);
    }

    public function test_a_code_is_refused_in_any_browser_but_the_one_that_asked(): void
    {
        [$scenario, $token, $spent] = $this->spentLink();

        $this->inAnotherBrowser();
        $asked = $this->keepOtpFlow($this->post(self::codeUrl($scenario, $token)));
        $code = $this->mailedOtpCode();

        // Another browser with its own flow cookie, and one with none at all.
        $this->inAnotherBrowser();
        $this->withCookie(OtpFlowCookie::NAME, SigningToken::generate());
        $this->assertWrongCode($this->post(self::verifyUrl($scenario, $token), ['code' => $code]));

        $this->inAnotherBrowser();
        $this->assertWrongCode($this->post(self::verifyUrl($scenario, $token), ['code' => $code]));

        $this->assertSame(1, SigningSession::query()->count(), 'Only the original session exists.');
        $this->assertNull($spent->refresh()->revoked_at);

        // Neither spent the asking browser's attempts: it can still use its code.
        $this->inAnotherBrowser();
        $this->keepOtpFlow($asked);
        $this->post(self::verifyUrl($scenario, $token), ['code' => $code])
            ->assertRedirect(GuestSigningScenario::sessionUrl($scenario->envelope));
    }

    public function test_a_code_asked_for_through_one_link_does_not_open_another(): void
    {
        [$scenario, $token] = $this->spentLink();

        // A second spent link for another recipient of the same envelope.
        $bob = $scenario->recipient('bob');
        $bobIssued = $scenario->invite($bob);
        $this->inAnotherBrowser();
        $this->startSigningSession($scenario, $bobIssued);
        $bobToken = GuestSigningScenario::tokenOf($bobIssued);

        $this->inAnotherBrowser();
        $this->keepOtpFlow($this->post(self::codeUrl($scenario, $token)));
        $code = $this->mailedOtpCode();

        $this->assertWrongCode($this->post(self::verifyUrl($scenario, $bobToken), ['code' => $code]));
    }

    public function test_five_wrong_codes_burn_the_code(): void
    {
        [$scenario, $token] = $this->spentLink();

        $this->inAnotherBrowser();
        $this->keepOtpFlow($this->post(self::codeUrl($scenario, $token)));
        $code = $this->mailedOtpCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->assertWrongCode($this->post(self::verifyUrl($scenario, $token), ['code' => $wrong]));
        }

        // The right code is now refused the same way, and the challenge is spent.
        $this->assertWrongCode($this->post(self::verifyUrl($scenario, $token), ['code' => $code]));

        $challenge = SigningOtpChallenge::query()->sole();
        $this->assertSame(5, (int) $challenge->attempts);
        $this->assertNotNull($challenge->burned_at);
        $this->assertNull($challenge->verified_at);
        $this->assertSame(1, SigningSession::query()->count());
    }

    public function test_a_second_press_inside_the_cooldown_mails_nothing_and_the_hourly_ceiling_holds(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-01T10:00:00Z'));
        [$scenario, $token] = $this->spentLink();

        $this->inAnotherBrowser();
        $replies = [$this->keepOtpFlow($this->post(self::codeUrl($scenario, $token)))];
        $replies[] = $this->post(self::codeUrl($scenario, $token));

        $this->assertSame(1, $this->otpMails(), 'Two presses inside the cooldown mailed twice.');

        // Past the cooldown each press mails again, up to three an hour for the recipient.
        foreach (['10:01:01', '10:02:02'] as $time) {
            $this->travelTo(CarbonImmutable::parse('2026-05-01T'.$time.'Z'));
            $replies[] = $this->post(self::codeUrl($scenario, $token));
        }

        $this->assertSame(3, $this->otpMails());

        $this->travelTo(CarbonImmutable::parse('2026-05-01T10:03:03Z'));
        $replies[] = $this->post(self::codeUrl($scenario, $token));

        $this->assertSame(3, $this->otpMails(), 'The hourly ceiling for one recipient did not hold.');

        // Over either limit, the reply is the same neutral page.
        $this->assertCount(1, array_unique(array_map(self::normalized(...), $replies)));

        // A new code burns the one before it, so only the latest is open.
        $this->assertSame(1, SigningOtpChallenge::query()->whereNull('burned_at')->count());

        $this->travelTo(CarbonImmutable::parse('2026-05-01T11:05:00Z'));
        $this->post(self::codeUrl($scenario, $token))->assertOk();
        $this->assertSame(4, $this->otpMails(), 'The ceiling is per hour, not forever.');
    }

    public function test_presses_from_one_client_are_capped_whatever_the_token(): void
    {
        config()->set('esign.signing.otp.reverify_per_ip_per_hour', 2);
        config()->set('queue.default', 'database');
        Queue::fake();

        [$scenario, $token] = $this->spentLink();

        $this->inAnotherBrowser();
        $replies = [];

        for ($i = 0; $i < 3; $i++) {
            $replies[] = $this->post(self::codeUrl($scenario, $i === 1 ? SigningToken::generate() : $token));
        }

        Queue::assertPushed(SendSpentLinkCode::class, 2);

        foreach ($replies as $reply) {
            $reply->assertOk();
        }

        $this->assertCount(1, array_unique(array_map(self::normalized(...), $replies)));
    }

    public function test_the_right_code_mints_a_new_invitation_revokes_the_spent_one_and_opens_a_session(): void
    {
        [$scenario, $token, $spent, $originalCookie] = $this->spentLink();

        $this->inAnotherBrowser();
        $this->keepOtpFlow($this->post(self::codeUrl($scenario, $token)));
        $code = $this->mailedOtpCode();

        $response = $this->post(self::verifyUrl($scenario, $token), ['code' => $code]);

        $response->assertRedirect(GuestSigningScenario::sessionUrl($scenario->envelope));
        $this->assertSame(303, $response->getStatusCode());
        $cookie = $this->signingCookieValue($response);

        $challenge = SigningOtpChallenge::query()->sole();
        $this->assertNotNull($challenge->verified_at);

        // A second session, admitted by the code, recorded as the resolver's sessions are.
        $session = SigningSession::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(2, SigningSession::query()->count());
        $this->assertSame(SigningVerification::LinkOtp, $session->verification_method);
        $this->assertSame($challenge->public_id, $session->otp_challenge_ref);

        // Through a fresh invitation, minted and spent in the request.
        $minted = RecipientInvitation::query()->findOrFail($session->invitation_id);
        $this->assertNotSame((int) $spent->getKey(), (int) $minted->getKey());
        $this->assertNotNull($minted->consumed_at);
        $this->assertNull($minted->revoked_at);

        // And the spent link is withdrawn, with the reason.
        $spent->refresh();
        $this->assertNotNull($spent->revoked_at);
        $this->assertSame(SpentLinkReverification::REVOKED_REASON, $spent->revoked_reason);

        // The trail says what happened, in so many words.
        $audit = AuditEvent::query()->where('action', 'signing.spent_link.reverified')->sole();
        $this->assertSame($spent->public_id, $audit->payload['spent_invitation']);
        $this->assertSame($minted->public_id, $audit->payload['invitation']);
        $this->assertSame($challenge->public_id, $audit->payload['otp_challenge']);
        $this->assertSame(
            'spent_link_reverify',
            AuditEvent::query()->where('action', 'signing.otp.verified')->sole()->payload['purpose'],
        );

        // The signer can carry on from here.
        $this->asSigner($cookie)
            ->get(GuestSigningScenario::sessionUrl($scenario->envelope))
            ->assertOk()
            ->assertSee($scenario->envelope->title);

        // The spent link leads nowhere now: not back to the original session, not to another
        // code, and the code that was used does not work twice.
        $this->inAnotherBrowser();
        $this->asSigner($originalCookie)
            ->get('/sign/'.$scenario->envelope->public_id.'/'.$token)
            ->assertForbidden();

        $this->inAnotherBrowser();
        $this->travel(5)->minutes();
        $this->post(self::codeUrl($scenario, $token))->assertOk();
        $this->assertSame(1, $this->otpMails());
    }

    public function test_the_code_used_once_does_not_open_a_second_session(): void
    {
        [$scenario, $token] = $this->spentLink();

        $this->inAnotherBrowser();
        $this->keepOtpFlow($this->post(self::codeUrl($scenario, $token)));
        $code = $this->mailedOtpCode();

        $this->post(self::verifyUrl($scenario, $token), ['code' => $code])->assertRedirect();
        $this->assertWrongCode($this->post(self::verifyUrl($scenario, $token), ['code' => $code]));
        $this->assertSame(2, SigningSession::query()->count());
    }

    public function test_where_the_envelope_requires_a_code_this_one_is_enough(): void
    {
        [$scenario, $token] = $this->spentLink();
        $scenario->envelope->forceFill(['require_otp' => true])->save();

        $this->inAnotherBrowser();
        $this->keepOtpFlow($this->post(self::codeUrl($scenario, $token)));

        $response = $this->post(self::verifyUrl($scenario, $token), ['code' => $this->mailedOtpCode()]);

        // Straight into the session: no second code is asked for or mailed.
        $response->assertRedirect(GuestSigningScenario::sessionUrl($scenario->envelope));
        $this->asSigner($this->signingCookieValue($response))
            ->get(GuestSigningScenario::sessionUrl($scenario->envelope))
            ->assertOk()
            ->assertSee($scenario->envelope->title);

        $this->assertSame(1, $this->otpMails());
        $this->assertSame(1, SigningOtpChallenge::query()->count());

        $session = SigningSession::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(SigningVerification::LinkOtp, $session->verification_method);
        $this->assertSame(SigningOtpChallenge::query()->sole()->public_id, $session->otp_challenge_ref);
    }

    public function test_a_wrong_code_and_a_never_issued_code_read_the_same(): void
    {
        [$scenario, $token] = $this->spentLink();

        // Never issued: nobody pressed the button.
        $this->inAnotherBrowser();
        $neverIssued = $this->post(self::verifyUrl($scenario, $token), ['code' => '123456']);

        // Never issued: the token is not a spent link at all.
        $unknown = $this->post(self::verifyUrl($scenario, SigningToken::generate()), ['code' => '123456']);

        // Wrong.
        $this->keepOtpFlow($this->post(self::codeUrl($scenario, $token)));
        $code = $this->mailedOtpCode();
        $wrong = $this->post(self::verifyUrl($scenario, $token), ['code' => $code === '123456' ? '654321' : '123456']);

        // Expired.
        $this->travel(11)->minutes();
        $expired = $this->post(self::verifyUrl($scenario, $token), ['code' => $code]);

        foreach ([$neverIssued, $unknown, $wrong, $expired] as $response) {
            $this->assertWrongCode($response);
        }

        $this->assertCount(
            1,
            array_unique(array_map(self::normalized(...), [$neverIssued, $unknown, $wrong, $expired])),
        );
    }

    /**
     * @return iterable<string, array{0: Closure(GuestSigningScenario, EnvelopeRecipient, RecipientInvitation): void}>
     */
    public static function ineligible(): iterable
    {
        yield 'the recipient has signed' => [static function (GuestSigningScenario $s, EnvelopeRecipient $r): void {
            $r->forceFill(['state' => RecipientState::Signed])->save();
        }];

        yield 'the recipient has declined' => [static function (GuestSigningScenario $s, EnvelopeRecipient $r): void {
            $r->forceFill(['state' => RecipientState::Declined])->save();
        }];

        yield 'the recipient was moved to another address' => [static function (GuestSigningScenario $s, EnvelopeRecipient $r): void {
            app(RecipientContactCorrector::class)->correct(
                $r->fresh(), $r->name, 'corrected.signer@example.test', AuditActor::system('tests'),
            );
        }];

        yield 'the envelope is completed' => [static function (GuestSigningScenario $s): void {
            $s->envelope->forceFill(['state' => EnvelopeState::Completed])->save();
        }];

        yield 'the envelope is voided' => [static function (GuestSigningScenario $s): void {
            $s->envelope->forceFill(['state' => EnvelopeState::Cancelled])->save();
        }];

        yield 'the envelope has expired' => [static function (GuestSigningScenario $s): void {
            $s->envelope->forceFill(['state' => EnvelopeState::Expired])->save();
        }];

        yield 'the sender withdrew the link' => [static function (GuestSigningScenario $s, EnvelopeRecipient $r, RecipientInvitation $i): void {
            $i->forceFill(['revoked_at' => CarbonImmutable::now(), 'revoked_reason' => 'sender_withdrew'])->save();
        }];
    }

    /**
     * @param  Closure(GuestSigningScenario, EnvelopeRecipient, RecipientInvitation): void  $change
     */
    #[DataProvider('ineligible')]
    public function test_nothing_is_mailed_when_nobody_may_sign_through_the_link(Closure $change): void
    {
        [$scenario, $token, $spent] = $this->spentLink();
        $eligible = $this->refusedTokens()['spent'];

        $change($scenario, $scenario->recipient('alice'), $spent);

        $this->inAnotherBrowser();
        $reply = $this->post(self::codeUrl($scenario, $token));

        $this->inAnotherBrowser();
        $control = $this->post(self::codeUrl($eligible[0], $eligible[1]));

        // The same page as a press that did mail a code, and only that one mailed.
        $this->assertSame(self::normalized($control), self::normalized($reply));
        $this->assertSame(1, $this->otpMails());
        $this->assertSame(
            $eligible[0]->recipient()->email,
            OutboundMail::query()->where('kind', MailKind::Otp->value)->sole()->to_email,
        );
    }

    public function test_correcting_a_recipients_address_withdraws_their_spent_links(): void
    {
        [$scenario, , $spent] = $this->spentLink();
        $recipient = $scenario->recipient('alice');

        app(RecipientContactCorrector::class)->correct(
            $recipient->fresh(), $recipient->name, 'corrected.signer@example.test', AuditActor::system('tests'),
        );

        $this->assertNotNull($spent->refresh()->revoked_at);
        $this->assertSame('contact_corrected', $spent->revoked_reason);
    }

    public function test_a_resend_withdraws_the_spent_links_and_the_new_invitation_still_works(): void
    {
        [$scenario, $token, $spent] = $this->spentLink();
        $recipient = $scenario->recipient('alice');
        // The scenario issues the first link directly; the mail scheduler is what would stamp this.
        $recipient->forceFill(['invited_at' => CarbonImmutable::now()])->save();

        $mail = app(InvitationResender::class)->resend($recipient->fresh(), AuditActor::system('tests'));

        // The old link is withdrawn with the reason, as a correction withdraws it.
        $this->assertNotNull($spent->refresh()->revoked_at);
        $this->assertSame(InvitationResender::SPENT_REVOKED_REASON, $spent->revoked_reason);
        $this->assertSame(
            1,
            AuditEvent::query()
                ->where('action', 'signing.invitation.revoked')
                ->get()
                ->filter(static fn (AuditEvent $event): bool => ($event->payload['reason'] ?? null) === InvitationResender::SPENT_REVOKED_REASON
                    && ($event->payload['spent'] ?? false) === true)
                ->count(),
        );

        // So it cannot ask for a code any more: the press reads the same, and nothing is mailed.
        $this->inAnotherBrowser();
        $this->post(self::codeUrl($scenario, $token))->assertOk();
        $this->assertSame(0, $this->otpMails());

        // The invitation the resend mailed is the way in now.
        $newToken = (string) last(explode('/', trim((string) parse_url((string) $mail->mailContext()->actionUrl, PHP_URL_PATH), '/')));
        $this->assertNotSame($token, $newToken);

        $this->inAnotherBrowser();
        $response = $this->post(GuestSigningScenario::startUrl($scenario->envelope, $newToken));
        $response->assertRedirect(GuestSigningScenario::sessionUrl($scenario->envelope));

        $this->asSigner($this->signingCookieValue($response))
            ->get(GuestSigningScenario::sessionUrl($scenario->envelope))
            ->assertOk()
            ->assertSee($scenario->envelope->title);
    }

    /**
     * A spent link: alice's invitation, on an envelope where alice and bob sign in parallel,
     * exchanged for a session in a browser this test then leaves.
     *
     * @return array{GuestSigningScenario, string, RecipientInvitation, string}
     */
    private function spentLink(): array
    {
        $scenario = GuestSigningScenario::sent(['field_schema' => SigningFixtures::parallelTwoSigners()]);
        $issued = $scenario->invite($scenario->recipient('alice'));
        $cookie = $this->startSigningSession($scenario, $issued);

        return [$scenario, GuestSigningScenario::tokenOf($issued), $issued->invitation->refresh(), $cookie];
    }

    /**
     * One token of each kind the refusal page is shown for, each on its own envelope so a
     * press on one does not touch another's recipient.
     *
     * @return array<string, array{GuestSigningScenario, string, RecipientInvitation|null}>
     */
    private function refusedTokens(): array
    {
        $unknown = GuestSigningScenario::sent();
        $unknown->invite();

        $spent = GuestSigningScenario::sent();
        $spentIssued = $spent->invite();
        $this->startSigningSession($spent, $spentIssued);

        $revoked = GuestSigningScenario::sent();
        $revokedIssued = $revoked->invite();
        $this->inAnotherBrowser();
        $this->startSigningSession($revoked, $revokedIssued);
        $revokedIssued->invitation->refresh()
            ->forceFill(['revoked_at' => CarbonImmutable::now(), 'revoked_reason' => 'sender_withdrew'])->save();

        $expired = GuestSigningScenario::sent();
        $expiredIssued = $expired->invite(ttlHours: 1);
        $this->inAnotherBrowser();
        $this->startSigningSession($expired, $expiredIssued);
        $expiredIssued->invitation->refresh()
            ->forceFill(['expires_at' => CarbonImmutable::now()->subMinute()])->save();

        $this->inAnotherBrowser();

        return [
            'unknown' => [$unknown, SigningToken::generate(), null],
            'spent' => [$spent, GuestSigningScenario::tokenOf($spentIssued), $spentIssued->invitation->refresh()],
            'revoked' => [$revoked, GuestSigningScenario::tokenOf($revokedIssued), $revokedIssued->invitation->refresh()],
            'expired' => [$expired, GuestSigningScenario::tokenOf($expiredIssued), $expiredIssued->invitation->refresh()],
        ];
    }

    private static function codeUrl(GuestSigningScenario $scenario, string $token): string
    {
        return '/sign/'.$scenario->envelope->public_id.'/'.$token.'/code';
    }

    private static function verifyUrl(GuestSigningScenario $scenario, string $token): string
    {
        return '/sign/'.$scenario->envelope->public_id.'/'.$token.'/code/verify';
    }

    private function otpMails(): int
    {
        return OutboundMail::query()->where('kind', MailKind::Otp->value)->count();
    }

    private function assertWrongCode(TestResponse $response): void
    {
        $response->assertStatus(422);
        $response->assertSee(self::WRONG_CODE_MESSAGE);
        $this->assertNull($response->getCookie(SigningCookie::NAME, false));
    }

    /**
     * The body with the only parts that may differ taken out: the envelope and token in the
     * URLs (which the visitor is already holding) and the CSRF token.
     */
    private static function normalized(TestResponse $response): string
    {
        $html = (string) $response->getContent();
        $html = (string) preg_replace('#/sign/[0-9A-Z]{26}/[A-Za-z0-9_-]{'.SigningToken::ENCODED_LENGTH.'}/#', '/sign/{envelope}/{token}/', $html);
        $html = (string) preg_replace('/name="_token" value="[^"]*"/', 'name="_token" value=""', $html);

        return $response->getStatusCode().' '.(string) preg_replace('/name="csrf-token" content="[^"]*"/', 'name="csrf-token" content=""', $html);
    }

    /** Every header but the cookies and the date, names and values. */
    private static function headerShape(TestResponse $response): string
    {
        $headers = $response->headers->all();
        unset($headers['set-cookie'], $headers['date']);
        ksort($headers);

        return json_encode($headers, JSON_THROW_ON_ERROR);
    }

    /** Which cookies were set and how, without their values. */
    private static function cookieShape(TestResponse $response): string
    {
        $shape = [];

        foreach ($response->headers->getCookies() as $cookie) {
            $shape[] = implode('|', [
                $cookie->getName(),
                $cookie->getPath(),
                (string) $cookie->getDomain(),
                $cookie->isSecure() ? 'secure' : '',
                $cookie->isHttpOnly() ? 'httponly' : '',
                (string) $cookie->getSameSite(),
                $cookie->getExpiresTime() === 0 ? 'session' : 'persistent',
            ]);
        }

        sort($shape);

        return implode("\n", $shape);
    }
}

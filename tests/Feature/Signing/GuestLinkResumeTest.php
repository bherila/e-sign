<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Delivery\Webhooks\Models\OutboxEvent;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Signing\Sessions\InvitationIssuer;
use App\Domain\Signing\Sessions\Models\RecipientInvitation;
use App\Domain\Signing\Sessions\Models\SigningSession;
use App\Domain\Signing\Sessions\SigningCookie;
use App\Domain\Signing\Sessions\SigningSessionManager;
use App\Domain\Signing\Sessions\SigningToken;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\GuestSigningScenario;
use Tests\Support\InteractsWithSigningSession;
use Tests\Support\SigningFixtures;
use Tests\TestCase;

/**
 * Following the original mail link again, after Continue has spent it.
 *
 * The invitation is one shot, so the second click on the link in the mail used to be "this
 * link cannot be used" even from the browser holding a live session for that very agreement.
 * Now that browser, and only that browser, is sent to its session page. Everything else —
 * no cookie, a dead session, another envelope's, another recipient's, one started from
 * another link, a revoked or expired invitation — gets exactly the refusal it got before, and
 * the GET stays harmless: nothing is consumed, started, extended, mailed or audited.
 */
class GuestLinkResumeTest extends TestCase
{
    use InteractsWithSigningSession;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_a_spent_link_from_the_browser_holding_its_session_returns_to_that_session(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-01T10:00:00Z'));

        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $cookie = $this->startSigningSession($scenario, $issued);

        // Later, so a sliding expiry would show up as a different value.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-01T10:30:00Z'));

        $before = $this->snapshot();

        $response = $this->asSigner($cookie)->get(GuestSigningScenario::landingUrl($issued));

        $response->assertRedirect(GuestSigningScenario::sessionUrl($scenario->envelope));
        $this->assertSame(303, $response->getStatusCode());
        $this->assertNull(
            $response->getCookie(SigningCookie::NAME, false),
            'A resume is not a new session; it issues no credential.',
        );
        $response->assertDontSee($scenario->envelope->title);

        $this->assertSame($before, $this->snapshot(), 'Following the link changed state on a GET.');

        $session = SigningSession::query()->firstOrFail();
        $this->assertTrue($session->expires_at->equalTo(CarbonImmutable::parse('2026-05-01T12:00:00Z')));
        $this->assertTrue($session->last_seen_at?->equalTo(CarbonImmutable::parse('2026-05-01T10:00:00Z')));

        // The page it points at is open to the same browser.
        $this->asSigner($cookie)->get(GuestSigningScenario::sessionUrl($scenario->envelope))->assertOk();
    }

    public function test_a_spent_link_without_a_session_cookie_is_refused_as_before(): void
    {
        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $this->startSigningSession($scenario, $issued);

        $this->inAnotherBrowser();

        $this->assertRefusedAsBefore($scenario, $this->get(GuestSigningScenario::landingUrl($issued)));
    }

    public function test_a_spent_link_with_another_envelopes_session_is_refused(): void
    {
        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $this->startSigningSession($scenario, $issued);

        $this->inAnotherBrowser();
        $other = GuestSigningScenario::sent();
        $otherCookie = $this->startSigningSession($other);

        $this->assertRefusedAsBefore(
            $scenario,
            $this->asSigner($otherCookie)->get(GuestSigningScenario::landingUrl($issued)),
        );
    }

    public function test_a_spent_link_with_another_recipients_session_on_the_same_envelope_is_refused(): void
    {
        $scenario = GuestSigningScenario::sent(['field_schema' => SigningFixtures::parallelTwoSigners()]);
        $aliceIssued = $scenario->invite($scenario->recipient('alice'));
        $this->startSigningSession($scenario, $aliceIssued);

        $this->inAnotherBrowser();
        $bobCookie = $this->startSigningSession($scenario, $scenario->invite($scenario->recipient('bob')));

        $this->assertRefusedAsBefore(
            $scenario,
            $this->asSigner($bobCookie)->get(GuestSigningScenario::landingUrl($aliceIssued)),
        );
    }

    public function test_rotation_ends_only_the_recipients_active_session_and_rolls_back_with_the_invitation(): void
    {
        $scenario = GuestSigningScenario::sent(['field_schema' => SigningFixtures::parallelTwoSigners()]);
        $alice = $scenario->recipient('alice');
        $this->startSigningSession($scenario, $scenario->invite($alice));
        $this->inAnotherBrowser();
        $this->startSigningSession($scenario, $scenario->invite($scenario->recipient('bob')));
        $first = SigningSession::query()->where('recipient_id', $alice->id)->sole();
        DB::beginTransaction();
        try {
            app(InvitationIssuer::class)->issue($alice);
            $this->assertSame('superseded', $first->refresh()->ended_reason);
        } finally {
            DB::rollBack();
        }
        $this->assertNull($first->refresh()->ended_at);
        app(InvitationIssuer::class)->reissue($alice);
        $this->assertSame('reissued', $first->refresh()->ended_reason);
        $this->assertNotNull($first->ended_at);
        $this->assertNull(SigningSession::query()->whereKeyNot($first->id)->sole()->ended_at);
    }

    public function test_a_spent_link_with_a_session_started_from_a_newer_link_is_refused(): void
    {
        $scenario = GuestSigningScenario::sent();
        $first = $scenario->invite();
        $this->startSigningSession($scenario, $first);

        // The sender sent a new link and the recipient used that one, in another browser.
        $this->inAnotherBrowser();
        $second = app(InvitationIssuer::class)->reissue($scenario->recipient());
        $secondCookie = $this->startSigningSession($scenario, $second);

        $this->assertRefusedAsBefore(
            $scenario,
            $this->asSigner($secondCookie)->get(GuestSigningScenario::landingUrl($first)),
        );
    }

    public function test_a_spent_link_with_an_expired_session_is_refused(): void
    {
        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $cookie = $this->startSigningSession($scenario, $issued);

        // Past the session window, well inside the invitation's.
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addHours(3));
        $expiresAt = SigningSession::query()->firstOrFail()->expires_at;

        $this->assertRefusedAsBefore(
            $scenario,
            $this->asSigner($cookie)->get(GuestSigningScenario::landingUrl($issued)),
        );

        $this->assertTrue(
            SigningSession::query()->firstOrFail()->expires_at->equalTo($expiresAt),
            'A dead session is not resurrected by following the link.',
        );
    }

    public function test_a_spent_link_with_an_ended_session_is_refused(): void
    {
        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $cookie = $this->startSigningSession($scenario, $issued);

        app(SigningSessionManager::class)->end(SigningSession::query()->firstOrFail(), 'synthetic_end');

        $this->assertRefusedAsBefore(
            $scenario,
            $this->asSigner($cookie)->get(GuestSigningScenario::landingUrl($issued)),
        );
    }

    public function test_a_revoked_invitation_is_refused_even_with_its_live_session(): void
    {
        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();
        $cookie = $this->startSigningSession($scenario, $issued);

        RecipientInvitation::query()->whereKey($issued->invitation->getKey())->update([
            'revoked_at' => CarbonImmutable::now(),
            'revoked_reason' => 'sender_withdrew',
        ]);

        $this->assertRefusedAsBefore(
            $scenario,
            $this->asSigner($cookie)->get(GuestSigningScenario::landingUrl($issued)),
            'invitation_revoked',
        );
    }

    public function test_an_expired_invitation_is_refused_even_with_its_live_session(): void
    {
        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite(ttlHours: 1);
        $cookie = $this->startSigningSession($scenario, $issued);

        // The invitation's hour is over; the session's two hours are not.
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(61));
        $this->assertTrue(SigningSession::query()->firstOrFail()->isLive());

        $this->assertRefusedAsBefore(
            $scenario,
            $this->asSigner($cookie)->get(GuestSigningScenario::landingUrl($issued)),
        );
    }

    public function test_an_unspent_link_still_renders_the_landing_page(): void
    {
        $scenario = GuestSigningScenario::sent();
        $issued = $scenario->invite();

        $response = $this->get(GuestSigningScenario::landingUrl($issued));

        $response->assertOk();
        $response->assertSee($scenario->envelope->title);
        $this->assertNull($issued->invitation->refresh()->consumed_at);
    }

    public function test_an_unspent_link_renders_the_landing_page_even_beside_a_live_session(): void
    {
        $scenario = GuestSigningScenario::sent();
        $cookie = $this->startSigningSession($scenario);

        // A newer link for the same recipient, opened in the browser holding the older session.
        $newer = app(InvitationIssuer::class)->reissue($scenario->recipient());

        $response = $this->asSigner($cookie)->get(GuestSigningScenario::landingUrl($newer));

        $response->assertOk();
        $response->assertSee($scenario->envelope->title);
        $this->assertNull($newer->invitation->refresh()->consumed_at);
        $this->assertSame(1, SigningSession::query()->count());
    }

    /**
     * The refusal a spent link got before this change: 403, the generic page with no title,
     * byte-identical to an unknown token's apart from the token in its own "Send me a code"
     * button, the reason kept to the view data.
     */
    private function assertRefusedAsBefore(
        GuestSigningScenario $scenario,
        TestResponse $response,
        string $reason = 'invitation_consumed',
    ): void {
        $response->assertForbidden();
        $response->assertSee('This link cannot be used');
        $response->assertDontSee($scenario->envelope->title);
        $this->assertNull($response->getCookie(SigningCookie::NAME, false));
        $response->assertViewHas('reason', $reason);
        $response->assertViewHas('title', null);

        $this->inAnotherBrowser();
        $unknown = $this->get('/sign/'.$scenario->envelope->public_id.'/'.SigningToken::generate());

        // The one difference is the token in the "Send me a code" form's action, which is the
        // URL the visitor is already holding.
        $this->assertSame(
            self::withoutTokenInAction((string) $unknown->getContent()),
            self::withoutTokenInAction((string) $response->getContent()),
        );
        $response->assertSee('Send me a code');
    }

    private static function withoutTokenInAction(string $html): string
    {
        return (string) preg_replace('#/[A-Za-z0-9_-]{'.SigningToken::ENCODED_LENGTH.'}/code"#', '/{token}/code"', $html);
    }

    /**
     * Every row a GET of the link must leave alone, sessions whole: the resume does not slide
     * the expiry the way the session page does.
     *
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'invitations' => RecipientInvitation::query()->orderBy('id')->get()->map->getAttributes()->all(),
            'sessions' => SigningSession::query()->orderBy('id')->get()->map->getAttributes()->all(),
            'audit' => AuditEvent::query()->count(),
            'mail' => OutboundMail::query()->count(),
            'events' => OutboxEvent::query()->count(),
        ];
    }
}

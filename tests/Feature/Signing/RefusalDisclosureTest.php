<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Domain\Signing\Sessions\SigningToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\GuestSigningScenario;
use Tests\Support\InteractsWithSigningSession;
use Tests\TestCase;

/**
 * A refusal says nothing about the agreement to a caller who has shown no right to it.
 *
 * An envelope identifier is in the URL of every signing page, so it ends up in browser history,
 * screenshots and support tickets. It is not a credential, and a refusal reached with it alone
 * — no cookie, a cookie for another agreement, or a token that does not resolve — used to print
 * the agreement's title. Each case below checks the rendered HTML and the data the view was
 * given, which is everything the page passes to the browser; there is no client-side page state
 * on this surface beyond it.
 *
 * The title is still shown where the caller holds a live credential for the envelope, which the
 * last two tests pin so the fix cannot be "never show a title".
 */
class RefusalDisclosureTest extends TestCase
{
    use InteractsWithSigningSession;
    use RefreshDatabase;

    private const TITLE = 'Synthetic Confidential Supply Agreement Quokkafern';

    public function test_a_signing_page_without_a_cookie_does_not_name_the_agreement(): void
    {
        $scenario = $this->titled();

        foreach (['', '/document'] as $suffix) {
            $this->assertGeneric($this->get(GuestSigningScenario::sessionUrl($scenario->envelope, $suffix)));
        }

        $this->assertGeneric($this->post(GuestSigningScenario::sessionUrl($scenario->envelope, '/accept'), []));
    }

    public function test_a_cookie_for_another_agreement_does_not_name_this_one(): void
    {
        $other = GuestSigningScenario::sent();
        $cookie = $this->startSigningSession($other);

        $scenario = $this->titled();

        $this->assertGeneric($this->asSigner($cookie)->get(GuestSigningScenario::sessionUrl($scenario->envelope)));
        $this->assertGeneric($this->asSigner($cookie)->get(GuestSigningScenario::sessionUrl($scenario->envelope, '/document')));
    }

    public function test_an_invitation_token_that_does_not_resolve_does_not_name_the_agreement(): void
    {
        $scenario = $this->titled();
        $scenario->invite();
        $bogus = SigningToken::generate();

        $this->assertGeneric($this->get('/sign/'.$scenario->envelope->public_id.'/'.$bogus));
        $this->assertGeneric($this->post(GuestSigningScenario::startUrl($scenario->envelope, $bogus)));
    }

    public function test_a_spent_invitation_token_does_not_name_the_agreement(): void
    {
        $scenario = $this->titled();
        $issued = $scenario->invite();
        $this->startSigningSession($scenario, $issued);
        $this->inAnotherBrowser();

        $this->assertGeneric($this->get(GuestSigningScenario::landingUrl($issued)));
        $this->assertGeneric($this->post(GuestSigningScenario::startUrl($scenario->envelope, GuestSigningScenario::tokenOf($issued))));
    }

    public function test_a_live_invitation_still_names_the_agreement_it_is_for(): void
    {
        $scenario = $this->titled();

        // The second signer's link resolves, but their turn has not come: a refusal, and one
        // the holder of that link may read the title on.
        $issued = $scenario->invite($scenario->recipient('seller'));

        $response = $this->get(GuestSigningScenario::landingUrl($issued));
        $response->assertForbidden();
        $response->assertSee(self::TITLE);
        $this->assertSame(self::TITLE, $response->viewData('title'));
    }

    public function test_a_live_session_still_names_the_agreement(): void
    {
        $scenario = $this->titled();
        $cookie = $this->startSigningSession($scenario);

        $this->asSigner($cookie)
            ->get(GuestSigningScenario::sessionUrl($scenario->envelope))
            ->assertOk()
            ->assertSee(self::TITLE);
    }

    private function titled(): GuestSigningScenario
    {
        $scenario = GuestSigningScenario::sent();
        $scenario->envelope->forceFill(['title' => self::TITLE])->save();

        return $scenario;
    }

    private function assertGeneric(TestResponse $response): void
    {
        $response->assertForbidden();
        $response->assertDontSee(self::TITLE, false);
        $response->assertDontSee('Quokkafern', false);
        $this->assertNull($response->viewData('title'));
    }
}

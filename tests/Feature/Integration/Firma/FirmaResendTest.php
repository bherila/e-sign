<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Firma;

use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FirmaFacadeScenario;
use Tests\Support\SigningFixtures;
use Tests\TestCase;

/**
 * `POST /signing-requests/{id}/resend` through the facade, onto the native "Resend
 * invitation": a fresh invitation to each named recipient, all or nothing.
 */
class FirmaResendTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/functions/v1/signing-request-api/signing-requests';

    protected function setUp(): void
    {
        parent::setUp();

        // The cooldown has its own test; everywhere else the send's own invitation is not
        // what is under test.
        config(['esign.signing.resend_cooldown_minutes' => 0]);
    }

    public function test_the_recipient_being_waited_on_is_sent_a_fresh_invitation(): void
    {
        $scenario = FirmaFacadeScenario::create();
        $issued = $scenario->credential();
        $envelope = $this->invited($scenario->sent());
        $buyer = $scenario->signing->recipient($envelope, 'buyer');
        $before = $this->invitationsTo($buyer);

        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$buyer->public_id],
        ], FirmaFacadeScenario::headers($issued))
            ->assertOk()
            ->assertJsonPath('signing_request_id', $envelope->public_id)
            ->assertJsonPath('recipients_notified', 1)
            ->assertJsonPath('recipients_failed', 0)
            ->assertJsonPath('recipients_suppressed', 0)
            ->assertJsonPath('recipients.0.id', $buyer->public_id)
            ->assertJsonPath('recipients.0.email', $buyer->email)
            ->assertJsonStructure(['message', 'signing_request_id', 'recipients_notified', 'recipients' => [['id', 'email', 'name']]]);

        $this->assertSame($before + 1, $this->invitationsTo($buyer));
    }

    public function test_a_later_signer_is_out_of_order_and_nobody_is_written_to(): void
    {
        $scenario = FirmaFacadeScenario::create();
        $issued = $scenario->credential();
        $envelope = $this->invited($scenario->sent());
        $buyer = $scenario->signing->recipient($envelope, 'buyer');
        $seller = $scenario->signing->recipient($envelope, 'seller');
        $before = $this->invitationsTo($buyer);

        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$buyer->public_id, $seller->public_id],
        ], FirmaFacadeScenario::headers($issued))
            ->assertStatus(409)
            ->assertJsonPath('error', 'invalid_signing_order')
            ->assertJsonPath('code', 'invalid_signing_order')
            ->assertJsonPath('details.current_order', $buyer->order_index)
            ->assertJsonPath('details.invalid_recipients.0.id', $seller->public_id)
            ->assertJsonCount(1, 'details.invalid_recipients');

        $this->assertSame($before, $this->invitationsTo($buyer));
        $this->assertSame(0, $this->invitationsTo($seller));
    }

    public function test_a_recipient_who_signed_is_refused_by_name(): void
    {
        $scenario = FirmaFacadeScenario::create();
        $issued = $scenario->credential();
        $envelope = $scenario->sent();
        $buyer = $scenario->signing->recipient($envelope, 'buyer');
        $scenario->signing->signAs($envelope, $buyer, 'session-buyer');
        $seller = $scenario->signing->recipient($this->invited($envelope->refresh()), 'seller');

        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$buyer->public_id, $seller->public_id],
        ], FirmaFacadeScenario::headers($issued))
            ->assertStatus(409)
            ->assertJsonPath('error', 'recipients_already_signed')
            ->assertJsonPath('details.invalid_recipients.0.id', $buyer->public_id)
            ->assertJsonPath('details.current_order', $seller->order_index);

        // The seller is the one now waited on, and a request naming only them goes through.
        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$seller->public_id],
        ], FirmaFacadeScenario::headers($issued))
            ->assertOk()
            ->assertJsonPath('recipients.0.id', $seller->public_id);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function closedRequests(): array
    {
        return [
            'cancelled' => ['cancelled', 'already_cancelled'],
            'declined' => ['declined', 'declined'],
            'expired' => ['expired', 'expired'],
            'completed' => ['completed', 'already_finished'],
        ];
    }

    #[DataProvider('closedRequests')]
    public function test_a_request_that_is_not_out_for_signature_says_why(string $state, string $error): void
    {
        $scenario = FirmaFacadeScenario::create();
        $issued = $scenario->credential();
        $envelope = $scenario->{$state}();
        $buyer = $scenario->signing->recipient($envelope, 'buyer');
        $mail = OutboundMail::query()->count();

        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$buyer->public_id],
        ], FirmaFacadeScenario::headers($issued))
            ->assertStatus(409)
            ->assertJsonPath('error', $error)
            ->assertJsonPath('code', $error);

        $this->assertSame($mail, OutboundMail::query()->count());
    }

    public function test_a_draft_has_not_been_sent(): void
    {
        $scenario = FirmaFacadeScenario::create();
        $issued = $scenario->credential();
        $envelope = $scenario->signing->draft();
        $buyer = $scenario->signing->recipient($envelope, 'buyer');

        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$buyer->public_id],
        ], FirmaFacadeScenario::headers($issued))
            ->assertStatus(409)
            ->assertJsonPath('error', 'not_sent');
    }

    public function test_a_request_past_its_deadline_but_not_yet_swept_has_expired(): void
    {
        $scenario = FirmaFacadeScenario::create();
        $issued = $scenario->credential();
        $envelope = $scenario->sent();
        Envelope::query()->whereKey($envelope->getKey())->update(['expires_at' => now()->subMinute()]);
        $buyer = $scenario->signing->recipient($envelope, 'buyer');

        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$buyer->public_id],
        ], FirmaFacadeScenario::headers($issued))
            ->assertStatus(409)
            ->assertJsonPath('error', 'expired');
    }

    public function test_inside_the_cooldown_it_is_too_soon_and_says_when_to_retry(): void
    {
        config(['esign.signing.resend_cooldown_minutes' => 10]);
        $scenario = FirmaFacadeScenario::create();
        $issued = $scenario->credential();
        $envelope = $this->invited($scenario->sent());
        $buyer = $scenario->signing->recipient($envelope, 'buyer');

        $first = $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$buyer->public_id],
        ], FirmaFacadeScenario::headers($issued));

        // The send's own invitation may already be inside the window; either way the second
        // of two back-to-back resends is.
        if ($first->status() === 200) {
            $first = $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
                'recipient_ids' => [$buyer->public_id],
            ], FirmaFacadeScenario::headers($issued));
        }
        $before = $this->invitationsTo($buyer);

        $first->assertStatus(429)
            ->assertJsonPath('error', 'too_soon')
            ->assertJsonPath('details.recipient.id', $buyer->public_id)
            ->assertHeader('Retry-After');
        $this->assertGreaterThan(0, (int) $first->headers->get('Retry-After'));

        $this->travel(11)->minutes();

        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$buyer->public_id],
        ], FirmaFacadeScenario::headers($issued))->assertOk();
        $this->assertSame($before + 1, $this->invitationsTo($buyer));
    }

    /**
     * All or nothing: two parallel signers, the second inside the cooldown. The first one's
     * invitation is rolled back with the refusal, so a retry after the window writes to each
     * of them exactly once.
     */
    public function test_one_recipient_too_soon_writes_to_nobody(): void
    {
        config(['esign.signing.resend_cooldown_minutes' => 10]);
        $scenario = FirmaFacadeScenario::create();
        $issued = $scenario->credential();
        $envelope = $this->invited($scenario->sent(['field_schema' => SigningFixtures::parallelTwoSigners()]));
        [$first, $second] = $envelope->recipients()->orderBy('id')->get()->all();

        $this->travel(11)->minutes();
        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$second->public_id],
        ], FirmaFacadeScenario::headers($issued))->assertOk();
        $before = [$this->invitationsTo($first), $this->invitationsTo($second)];

        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$first->public_id, $second->public_id],
        ], FirmaFacadeScenario::headers($issued))
            ->assertStatus(429)
            ->assertJsonPath('details.recipient.id', $second->public_id);

        $this->assertSame($before, [$this->invitationsTo($first), $this->invitationsTo($second)]);
    }

    public function test_a_custom_message_is_refused_by_name_rather_than_dropped(): void
    {
        $scenario = FirmaFacadeScenario::create();
        $issued = $scenario->credential();
        $envelope = $scenario->sent();
        $buyer = $scenario->signing->recipient($envelope, 'buyer');
        $before = $this->invitationsTo($buyer);

        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$buyer->public_id],
            'custom_message' => 'Gentle reminder.',
        ], FirmaFacadeScenario::headers($issued))
            ->assertStatus(501)
            ->assertJsonPath('error', 'unsupported')
            ->assertJsonPath('details.unsupported_option', 'custom_message');

        $this->assertSame($before, $this->invitationsTo($buyer));
    }

    public function test_an_unknown_recipient_or_an_empty_list_is_refused(): void
    {
        $scenario = FirmaFacadeScenario::create();
        $issued = $scenario->credential();
        $envelope = $scenario->sent();
        $other = $scenario->sent();

        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$scenario->signing->recipient($other, 'buyer')->public_id],
        ], FirmaFacadeScenario::headers($issued))
            ->assertStatus(404)
            ->assertJsonPath('error', 'not_found');

        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [],
        ], FirmaFacadeScenario::headers($issued))
            ->assertStatus(400);
    }

    public function test_a_credential_without_write_scope_cannot_resend(): void
    {
        $scenario = FirmaFacadeScenario::create();
        $issued = $scenario->credential(scopes: [
            Scope::EnvelopesRead,
            Scope::CompatFirmaV1,
        ]);
        $envelope = $scenario->sent();
        $buyer = $scenario->signing->recipient($envelope, 'buyer');

        $this->postJson(self::BASE.'/'.$envelope->public_id.'/resend', [
            'recipient_ids' => [$buyer->public_id],
        ], FirmaFacadeScenario::headers($issued))
            ->assertStatus(403);
    }

    /**
     * Mark whoever the envelope waits on as invited. The scenario drives the state machine
     * without the delivery sink, so nothing has stamped `invited_at`; the native resend
     * tests do the same.
     */
    private function invited(Envelope $envelope): Envelope
    {
        EnvelopeRecipient::query()
            ->where('envelope_id', $envelope->getKey())
            ->where('state', RecipientState::Active->value)
            ->whereNull('invited_at')
            ->update(['invited_at' => now()]);

        return $envelope->refresh();
    }

    private function invitationsTo(EnvelopeRecipient $recipient): int
    {
        return OutboundMail::query()
            ->where('kind', MailKind::Invitation->value)
            ->where('related_type', $recipient->getMorphClass())
            ->where('related_id', (string) $recipient->getKey())
            ->count();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Domain\Delivery\Mail\Jobs\SendOutboundMail;
use App\Domain\Delivery\Mail\MailEventSource;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\MailState;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\EnvelopeStateMachine;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Envelopes\ValueSource;
use App\Domain\Signing\Exceptions\RecipientNotEligible;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeFieldValue;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\InvitationIssuer;
use App\Domain\Signing\Sessions\Models\RecipientInvitation;
use App\Domain\Signing\Sessions\OtpChallenges;
use App\Domain\Signing\Sessions\OtpFlow;
use App\Domain\Signing\Sessions\OtpPurpose;
use App\Domain\Signing\Sessions\SigningSessionManager;
use App\Domain\Signing\Sessions\SigningToken;
use App\Domain\Signing\Sessions\SigningVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Support\DocumentWorkspace;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * "Correct details" after send: a recipient's name or address fixed before they acted, the old
 * address left with nothing that works, and a fresh invitation to the new one.
 */
final class AgreementContactCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([SendOutboundMail::class]);

        $this->scenario = NativeApiScenario::create();
        $this->sender = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Sender);
    }

    public function test_correcting_a_bounced_address_withdraws_everything_the_old_one_was_given_and_reinvites(): void
    {
        [$envelope, $buyer] = $this->invited();
        $old = $this->invitationTo($buyer);
        $this->bounced($old);

        $issuer = $this->app->make(InvitationIssuer::class);
        $link = $issuer->issue($buyer);
        $session = $this->app->make(SigningSessionManager::class)
            ->start($link->invitation, Request::create('/sign'), SigningVerification::Link, $issuer)
            ->session;
        $flow = new OtpFlow(SigningToken::generate(), $link->invitation->getKey());
        $code = $this->app->make(OtpChallenges::class)->issue($buyer, $envelope, OtpPurpose::SessionStart, Request::create('/sign'), $flow);
        $code->forceFill(['verified_at' => Carbon::now()])->save();
        $this->assertTrue($this->app->make(OtpChallenges::class)->hasRecentVerification($buyer, OtpPurpose::SessionStart, $flow));

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$buyer->public_id}/contact"), [
                'name' => $buyer->name,
                'email' => ' buyer.fixed@example.test ',
            ])
            ->assertOk()
            ->assertJsonPath('correction.changed', ['email'])
            ->assertJsonPath('correction.reinvited', true)
            ->assertJsonPath("deliveries.{$buyer->public_id}.state", 'queued')
            ->assertJsonPath("deliveries.{$buyer->public_id}.needs_attention", false);

        $buyer->refresh();
        $this->assertSame('buyer.fixed@example.test', $buyer->email);
        $this->assertSame('buyer.fixed@example.test', $buyer->identity_snapshot['email']);
        $this->assertSame(RecipientState::Active, $buyer->state);

        // The old address has nothing that works: no live link but the new one, no open session,
        // no code that counts.
        $live = RecipientInvitation::query()->where('recipient_id', $buyer->getKey())->whereNull('revoked_at')->whereNull('consumed_at')->get();
        $this->assertCount(1, $live);
        $this->assertNotSame($link->invitation->getKey(), $live->first()?->getKey());
        $this->assertNotNull($session->fresh()?->ended_at);
        $this->assertSame('contact_corrected', $session->fresh()?->ended_reason);
        $this->assertNotNull($code->fresh()?->burned_at);
        $this->assertFalse($this->app->make(OtpChallenges::class)->hasRecentVerification($buyer, OtpPurpose::SessionStart, $flow));

        // A fresh invitation to the new address; the old message keeps its bounce.
        $latest = $this->invitationTo($buyer);
        $this->assertNotSame($old->getKey(), $latest->getKey());
        $this->assertSame('buyer.fixed@example.test', $latest->to_email);
        $this->assertSame(MailState::Bounced, $old->fresh()?->state);

        $this->assertDatabaseHas('esign_audit_events', ['action' => 'signing.recipient.contact_corrected', 'actor_id' => (string) $this->sender->getKey()]);
        $this->assertDatabaseHas('esign_audit_events', ['action' => 'delivery.invitation.resent_after_correction']);

        // The audit names what changed, not the addresses.
        $audit = json_encode(\DB::table('esign_audit_events')->where('action', 'signing.recipient.contact_corrected')->sole());
        $this->assertIsString($audit);
        $this->assertStringNotContainsString('buyer@example.test', $audit);
        $this->assertStringNotContainsString('buyer.fixed@example.test', $audit);

        $this->assertSame(EnvelopeState::Sent, $envelope->fresh()?->state);
    }

    public function test_the_cooldown_does_not_hold_up_the_invitation_to_a_corrected_address(): void
    {
        [$envelope, $buyer] = $this->invited();

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$buyer->public_id}/contact"), ['name' => $buyer->name, 'email' => 'buyer.fixed@example.test'])
            ->assertOk()
            ->assertJsonPath('correction.reinvited', true);
    }

    public function test_a_name_only_correction_withdraws_nothing_and_sends_nothing(): void
    {
        [$envelope, $buyer] = $this->invited();
        $link = $this->app->make(InvitationIssuer::class)->issue($buyer);
        $mails = OutboundMail::query()->count();

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$buyer->public_id}/contact"), ['name' => 'Buyer Corrected-Spelling', 'email' => $buyer->email])
            ->assertOk()
            ->assertJsonPath('correction.changed', ['name'])
            ->assertJsonPath('correction.reinvited', false);

        $this->assertSame('Buyer Corrected-Spelling', $buyer->fresh()?->name);
        $this->assertNull($link->invitation->fresh()?->revoked_at);
        $this->assertSame($mails, OutboundMail::query()->count());
    }

    public function test_a_view_from_the_old_address_is_forgotten_and_a_spelling_fix_keeps_it(): void
    {
        [$envelope, $buyer] = $this->invited();
        $buyer->forceFill(['viewed_at' => now()])->save();

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$buyer->public_id}/contact"), ['name' => 'Buyer Respelled', 'email' => $buyer->email])
            ->assertOk();
        $this->assertNotNull($buyer->fresh()?->viewed_at);

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$buyer->public_id}/contact"), ['name' => 'Buyer Respelled', 'email' => 'buyer.fixed@example.test'])
            ->assertOk();
        $this->assertNull($buyer->fresh()?->viewed_at);
    }

    public function test_a_later_stage_recipient_is_corrected_without_being_written_to_early(): void
    {
        [$envelope] = $this->invited();
        $seller = $this->scenario->signing->recipient($envelope, 'seller');
        $this->assertSame(RecipientState::Pending, $seller->state);
        $mails = OutboundMail::query()->count();

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$seller->public_id}/contact"), ['name' => $seller->name, 'email' => 'seller.fixed@example.test'])
            ->assertOk()
            ->assertJsonPath('correction.changed', ['email'])
            ->assertJsonPath('correction.reinvited', false);

        $this->assertSame('seller.fixed@example.test', $seller->fresh()?->email);
        $this->assertSame($mails, OutboundMail::query()->count());
    }

    public function test_an_address_cannot_change_once_the_recipient_has_filled_in_fields(): void
    {
        [$envelope, $buyer] = $this->invited();

        EnvelopeFieldValue::query()->create([
            'envelope_id' => $envelope->getKey(),
            'recipient_id' => $buyer->getKey(),
            'schema_field_id' => 'synthetic_field',
            'value' => 'typed by whoever held the old link',
            'value_sha256' => hash('sha256', 'synthetic'),
            'set_by' => ValueSource::Recipient,
        ]);

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$buyer->public_id}/contact"), ['name' => $buyer->name, 'email' => 'buyer.fixed@example.test'])
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'values_submitted');

        $this->assertSame('buyer@example.test', $buyer->fresh()?->email);
    }

    /**
     * A save from the old address's session that passed its session check just before the
     * correction committed: its values must not land on the corrected recipient.
     */
    public function test_a_save_already_in_flight_under_the_old_address_is_refused_once_it_is_corrected(): void
    {
        [$envelope, $buyer] = $this->invited();
        // What the middleware loaded for the in-flight request, before the correction.
        $loadedBeforeCorrection = EnvelopeRecipient::query()->findOrFail($buyer->getKey());

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$buyer->public_id}/contact"), ['name' => $buyer->name, 'email' => 'buyer.fixed@example.test'])
            ->assertOk();

        try {
            $this->app->make(EnvelopeStateMachine::class)->submitValues($loadedBeforeCorrection, ['any_field' => 'typed by whoever held the old link']);
            $this->fail('A save begun under the old address must not land after the correction.');
        } catch (RecipientNotEligible $refused) {
            $this->assertStringContainsString('changed their email address', $refused->getMessage());
        }

        $this->assertSame(0, EnvelopeFieldValue::query()->where('recipient_id', $buyer->getKey())->where('set_by', ValueSource::Recipient)->count());
    }

    public function test_a_decline_already_in_flight_under_the_old_address_is_refused_once_it_is_corrected(): void
    {
        [$envelope, $buyer] = $this->invited();
        $loadedBeforeCorrection = EnvelopeRecipient::query()->findOrFail($buyer->getKey());

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$buyer->public_id}/contact"), ['name' => $buyer->name, 'email' => 'buyer.fixed@example.test'])
            ->assertOk();

        try {
            $this->app->make(EnvelopeStateMachine::class)->decline($loadedBeforeCorrection, 'Declined by whoever held the old link.');
            $this->fail('A decline begun under the old address must not end the agreement after the correction.');
        } catch (RecipientNotEligible $refused) {
            $this->assertStringContainsString('changed their email address', $refused->getMessage());
        }

        $this->assertSame(RecipientState::Active, $buyer->fresh()?->state);
        $this->assertNotSame(EnvelopeState::Declined, $envelope->fresh()?->state);
    }

    public function test_a_recipient_who_has_acted_cannot_be_corrected(): void
    {
        [$envelope, $buyer] = $this->invited();
        $this->scenario->signing->signAs($envelope, $buyer);

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$buyer->public_id}/contact"), ['name' => $buyer->name, 'email' => 'buyer.fixed@example.test'])
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'already_acted');

        $this->assertSame('buyer@example.test', $buyer->fresh()?->email);
    }

    public function test_a_closed_agreement_cannot_be_corrected(): void
    {
        [$envelope, $buyer] = $this->invited();
        $this->scenario->signing->machine()->cancel($envelope, 'Withdrawn.');

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$buyer->public_id}/contact"), ['name' => $buyer->name, 'email' => 'buyer.fixed@example.test'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'illegal_transition');

        $this->assertSame('buyer@example.test', $buyer->fresh()?->email);
    }

    public function test_only_a_member_who_may_manage_agreements_sees_or_uses_the_correction(): void
    {
        [$envelope, $buyer] = $this->invited();
        $auditor = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Auditor);

        $this->actingAs($this->sender)->getJson($this->url($envelope))
            ->assertOk()
            ->assertJsonPath("contactCorrections.{$buyer->public_id}", url($this->url($envelope, "/recipients/{$buyer->public_id}/contact")));

        $this->actingAs($auditor)->getJson($this->url($envelope))
            ->assertOk()
            ->assertJsonPath('contactCorrections', []);

        $this->actingAs($auditor)
            ->patchJson($this->url($envelope, "/recipients/{$buyer->public_id}/contact"), ['name' => $buyer->name, 'email' => 'buyer.fixed@example.test'])
            ->assertForbidden();
    }

    public function test_the_address_must_be_an_address(): void
    {
        [$envelope, $buyer] = $this->invited();

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$buyer->public_id}/contact"), ['name' => $buyer->name, 'email' => 'not an address'])
            ->assertStatus(422);
    }

    public function test_a_recipient_of_another_agreement_is_not_found(): void
    {
        [$envelope] = $this->invited();
        [, $otherBuyer] = $this->invited();

        $this->actingAs($this->sender)
            ->patchJson($this->url($envelope, "/recipients/{$otherBuyer->public_id}/contact"), ['name' => 'X', 'email' => 'x@example.test'])
            ->assertNotFound();
    }

    /**
     * @return array{Envelope, EnvelopeRecipient}
     */
    private function invited(): array
    {
        $envelope = $this->scenario->signing->sent();
        $buyer = $this->scenario->signing->recipient($envelope, 'buyer');
        $buyer->forceFill(['invited_at' => now()])->save();

        OutboundMail::factory()->sentToProvider()->create([
            'workspace_id' => $envelope->workspace_id,
            'kind' => MailKind::Invitation,
            'to_email' => $buyer->email,
            'related_type' => $buyer->getMorphClass(),
            'related_id' => (string) $buyer->getKey(),
        ]);

        return [$envelope, $buyer->refresh()];
    }

    private function invitationTo(EnvelopeRecipient $recipient): OutboundMail
    {
        return OutboundMail::query()
            ->where('kind', MailKind::Invitation->value)
            ->where('related_id', (string) $recipient->getKey())
            ->orderByDesc('id')
            ->firstOrFail();
    }

    private function bounced(OutboundMail $mail): void
    {
        $mail->applyFeedbackState(MailState::Bounced, Carbon::now());
        $mail->recordEvent(MailEventSource::Brevo, 'hardBounce', [
            'bounce_report' => ['type' => 'hard', 'sub_type' => null, 'message' => '550 user unknown'],
        ]);
    }

    private function url(Envelope $envelope, string $suffix = ''): string
    {
        return '/workspaces/'.$this->scenario->workspace->public_id.'/agreements/'.$envelope->public_id.$suffix;
    }
}

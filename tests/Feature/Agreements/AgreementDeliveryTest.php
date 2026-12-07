<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Domain\Delivery\Mail\Jobs\SendOutboundMail;
use App\Domain\Delivery\Mail\MailEventSource;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\MailState;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Delivery\Mail\RecipientDeliveryReader;
use App\Domain\Identity\Credentials\Scope;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\Models\RecipientInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\DocumentWorkspace;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * What the sender sees about whether their invitations arrived, and what they can do about one
 * that did not: the in-app alert (on the agreement and across the workspace) and "Resend
 * invitation". No email is sent to anybody about a bounce.
 */
final class AgreementDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    private User $sender;

    private User $auditor;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([SendOutboundMail::class]);

        $this->scenario = NativeApiScenario::create();
        $this->sender = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Sender);
        $this->auditor = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Auditor);
    }

    public function test_a_bounced_invitation_is_shown_with_its_reason_and_can_be_resent(): void
    {
        [$envelope, $buyer] = $this->invited();
        $this->bounced($this->invitationTo($buyer), 'hard', '550 5.1.1 user unknown');

        $this->actingAs($this->sender)
            ->getJson($this->url($envelope))
            ->assertOk()
            ->assertJsonPath("deliveries.{$buyer->public_id}.kind", 'invitation')
            ->assertJsonPath("deliveries.{$buyer->public_id}.state", 'bounced')
            ->assertJsonPath("deliveries.{$buyer->public_id}.bounce.type", 'hard')
            ->assertJsonPath("deliveries.{$buyer->public_id}.bounce.message", '550 5.1.1 user unknown')
            ->assertJsonPath("deliveries.{$buyer->public_id}.needs_attention", true)
            ->assertJsonPath("deliveries.{$buyer->public_id}.resend_url", url($this->url($envelope, "/recipients/{$buyer->public_id}/resend-invitation")));
    }

    public function test_the_native_api_carries_the_same_delivery_on_each_recipient(): void
    {
        [$envelope, $buyer] = $this->invited();
        $this->bounced($this->invitationTo($buyer), 'hard', '550 5.1.1 user unknown');
        $seller = $this->recipient($envelope, 'seller');

        $response = $this->getJson(
            '/api/v1/envelopes/'.$envelope->public_id,
            NativeApiScenario::headers($this->scenario->credential([Scope::EnvelopesRead])),
        )->assertOk();

        $recipients = collect($response->json('recipients'))->keyBy('id');

        $this->assertSame(
            app(RecipientDeliveryReader::class)->forEnvelope($envelope)[$buyer->public_id]->toArray(),
            $recipients[$buyer->public_id]['delivery'],
        );
        $this->assertSame('bounced', $recipients[$buyer->public_id]['delivery']['state']);
        $this->assertSame('hard', $recipients[$buyer->public_id]['delivery']['bounce']['type']);
        $this->assertTrue($recipients[$buyer->public_id]['delivery']['needs_attention']);

        // Never sent anything yet: null, not an empty object.
        $this->assertNull($recipients[$seller->public_id]['delivery']);
    }

    public function test_resending_writes_a_new_invitation_with_a_fresh_link_and_audits_the_sender(): void
    {
        [$envelope, $buyer] = $this->invited();
        $original = $this->invitationTo($buyer);
        $this->bounced($original, 'soft', 'mailbox full');
        $this->travel(11)->minutes();

        $before = RecipientInvitation::query()->where('recipient_id', $buyer->getKey())->count();

        $this->actingAs($this->sender)
            ->postJson($this->url($envelope, "/recipients/{$buyer->public_id}/resend-invitation"))
            ->assertOk()
            ->assertJsonPath("deliveries.{$buyer->public_id}.state", 'queued')
            ->assertJsonPath("deliveries.{$buyer->public_id}.needs_attention", false);

        $latest = OutboundMail::query()->where('kind', MailKind::Invitation->value)->orderByDesc('id')->first();
        $this->assertNotNull($latest);
        $this->assertNotSame($original->getKey(), $latest->getKey());
        $this->assertSame('buyer@example.test', $latest->to_email);
        $this->assertSame(MailState::Queued, $latest->state);
        // The original keeps its bounce: it is the record of what happened to it.
        $this->assertSame(MailState::Bounced, $original->fresh()?->state);

        // A fresh link, and the old one is dead.
        $this->assertSame($before + 1, RecipientInvitation::query()->where('recipient_id', $buyer->getKey())->count());
        $this->assertSame(1, RecipientInvitation::query()->where('recipient_id', $buyer->getKey())->whereNull('revoked_at')->count());

        $this->assertDatabaseHas('esign_audit_events', [
            'action' => 'delivery.invitation.resent',
            'actor_type' => 'user',
            'actor_id' => (string) $this->sender->getKey(),
        ]);

        // Nothing in the signing state moved.
        $this->assertSame(RecipientState::Active, $buyer->fresh()?->state);
        $this->assertSame(EnvelopeState::Sent, $envelope->fresh()?->state);
    }

    public function test_a_second_resend_inside_the_cooldown_is_refused_and_mails_nobody(): void
    {
        [$envelope, $buyer] = $this->invited();
        $this->travel(11)->minutes();

        $this->actingAs($this->sender)
            ->postJson($this->url($envelope, "/recipients/{$buyer->public_id}/resend-invitation"))
            ->assertOk();

        $count = OutboundMail::query()->count();

        $this->actingAs($this->sender)
            ->postJson($this->url($envelope, "/recipients/{$buyer->public_id}/resend-invitation"))
            ->assertStatus(429)
            ->assertJsonPath('error.details.reason', 'too_soon');

        $this->assertSame($count, OutboundMail::query()->count());
    }

    public function test_a_recipient_who_is_not_being_waited_on_cannot_be_resent_to(): void
    {
        [$envelope] = $this->invited();
        $seller = $this->recipient($envelope, 'seller');
        $this->travel(11)->minutes();

        // The seller's stage has not been reached: writing to them would disclose the
        // agreement early.
        $this->assertSame(RecipientState::Pending, $seller->state);

        $this->actingAs($this->sender)
            ->postJson($this->url($envelope, "/recipients/{$seller->public_id}/resend-invitation"))
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'not_waiting');

        $this->actingAs($this->sender)
            ->getJson($this->url($envelope))
            ->assertJsonMissingPath("deliveries.{$seller->public_id}");
    }

    public function test_a_closed_agreement_cannot_be_resent_and_raises_no_alert(): void
    {
        [$envelope, $buyer] = $this->invited();
        $this->bounced($this->invitationTo($buyer), 'hard');
        $envelope->forceFill(['state' => EnvelopeState::Cancelled, 'cancelled_at' => now()])->save();
        $this->travel(11)->minutes();

        $this->actingAs($this->sender)
            ->postJson($this->url($envelope, "/recipients/{$buyer->public_id}/resend-invitation"))
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'not_open');

        $this->actingAs($this->sender)
            ->getJson($this->url($envelope))
            ->assertJsonPath("deliveries.{$buyer->public_id}.state", 'bounced')
            ->assertJsonPath("deliveries.{$buyer->public_id}.needs_attention", false)
            ->assertJsonPath("deliveries.{$buyer->public_id}.resend_url", null);
    }

    public function test_a_member_who_may_not_manage_agreements_sees_the_status_but_cannot_resend(): void
    {
        [$envelope, $buyer] = $this->invited();
        $this->bounced($this->invitationTo($buyer), 'hard');
        $this->travel(11)->minutes();

        $this->actingAs($this->auditor)
            ->getJson($this->url($envelope))
            ->assertJsonPath("deliveries.{$buyer->public_id}.state", 'bounced')
            ->assertJsonPath("deliveries.{$buyer->public_id}.resend_url", null);

        $this->actingAs($this->auditor)
            ->postJson($this->url($envelope, "/recipients/{$buyer->public_id}/resend-invitation"))
            ->assertForbidden();
    }

    public function test_a_recipient_of_another_agreement_is_not_found(): void
    {
        [$envelope] = $this->invited();
        [, $otherBuyer] = $this->invited();

        $this->actingAs($this->sender)
            ->postJson($this->url($envelope, "/recipients/{$otherBuyer->public_id}/resend-invitation"))
            ->assertNotFound();
    }

    public function test_the_agreements_list_alerts_whoever_may_act_and_nobody_else(): void
    {
        [$envelope, $buyer] = $this->invited(['title' => 'Synthetic bounced NDA']);
        $this->bounced($this->invitationTo($buyer), 'hard');
        [, $fine] = $this->invited(['title' => 'Synthetic delivered NDA']);
        $this->invitationTo($fine)->applyFeedbackState(MailState::Delivered);

        $page = $this->listPage($this->sender);
        $this->assertCount(1, $page['attention']);
        $this->assertSame($envelope->public_id, $page['attention'][0]['envelopeId']);
        $this->assertSame('Synthetic bounced NDA', $page['attention'][0]['title']);
        $this->assertSame('bounced', $page['attention'][0]['state']);
        $this->assertSame('hard', $page['attention'][0]['bounceType']);
        $this->assertSame('buyer@example.test', $page['attention'][0]['recipientEmail']);

        $this->assertSame([], $this->listPage($this->auditor)['attention']);
    }

    public function test_the_workspace_alert_costs_the_same_few_queries_however_many_agreements_bounced(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->app->make(RecipientDeliveryReader::class)->needingAttention($this->scenario->workspace);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        [, $buyer] = $this->invited();
        $this->bounced($this->invitationTo($buyer), 'hard', 'unknown user');
        $one = $count();

        for ($i = 0; $i < 4; $i++) {
            [, $another] = $this->invited();
            $this->bounced($this->invitationTo($another), 'hard', 'unknown user');
        }

        $this->assertCount(5, $this->app->make(RecipientDeliveryReader::class)->needingAttention($this->scenario->workspace));
        $this->assertSame($one, $count());
    }

    public function test_an_agreement_past_its_deadline_cannot_be_resent_before_the_sweep_marks_it(): void
    {
        [$envelope, $buyer] = $this->invited();
        $this->bounced($this->invitationTo($buyer), 'hard');
        $envelope->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->travel(11)->minutes();

        // Still `sent`: the expiry sweep has not run.
        $this->assertSame(EnvelopeState::Sent, $envelope->fresh()?->state);

        $this->actingAs($this->sender)
            ->getJson($this->url($envelope))
            ->assertOk()
            ->assertJsonPath("deliveries.{$buyer->public_id}.resend_url", null)
            ->assertJsonPath("deliveries.{$buyer->public_id}.needs_attention", false);

        $this->actingAs($this->sender)
            ->postJson($this->url($envelope, "/recipients/{$buyer->public_id}/resend-invitation"))
            ->assertStatus(409)
            ->assertJsonPath('error.details.reason', 'not_open');
    }

    public function test_the_alert_clears_when_the_address_is_no_longer_the_recipients_or_they_sign(): void
    {
        [, $buyer] = $this->invited();
        $this->bounced($this->invitationTo($buyer), 'hard');
        $this->assertCount(1, $this->listPage($this->sender)['attention']);

        $buyer->forceFill(['email' => 'buyer.corrected@example.test'])->save();
        $this->assertSame([], $this->listPage($this->sender)['attention']);

        $buyer->forceFill(['email' => 'buyer@example.test', 'state' => RecipientState::Signed, 'signed_at' => now()])->save();
        $this->assertSame([], $this->listPage($this->sender)['attention']);
    }

    /**
     * A sent envelope whose first-stage recipient has an invitation on record, as the mail
     * scheduler would have written it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array{Envelope, EnvelopeRecipient}
     */
    private function invited(array $overrides = []): array
    {
        $envelope = $this->scenario->signing->sent($overrides);
        $buyer = $this->recipient($envelope, 'buyer');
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

    private function recipient(Envelope $envelope, string $schemaRecipientId): EnvelopeRecipient
    {
        return $this->scenario->signing->recipient($envelope, $schemaRecipientId);
    }

    private function invitationTo(EnvelopeRecipient $recipient): OutboundMail
    {
        return OutboundMail::query()
            ->where('kind', MailKind::Invitation->value)
            ->where('related_id', (string) $recipient->getKey())
            ->orderByDesc('id')
            ->firstOrFail();
    }

    private function bounced(OutboundMail $mail, string $type, ?string $message = null): void
    {
        $mail->applyFeedbackState(MailState::Bounced, Carbon::now());
        $mail->recordEvent(MailEventSource::Brevo, $type === 'hard' ? 'hardBounce' : 'softBounce', [
            'state_before' => 'sent_to_provider',
            'state_after' => 'bounced',
            'state_changed' => true,
            'bounce_report' => ['type' => $type, 'sub_type' => null, 'message' => $message],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function listPage(User $user): array
    {
        $html = $this->actingAs($user)
            ->get('/workspaces/'.$this->scenario->workspace->public_id.'/agreements')
            ->assertOk()
            ->getContent();

        $this->assertIsString($html);
        $this->assertSame(1, preg_match('/data-page="([^"]*)"/', $html, $matches));

        $page = json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5), true);
        $this->assertIsArray($page);

        return $page;
    }

    private function url(Envelope $envelope, string $suffix = ''): string
    {
        return '/workspaces/'.$this->scenario->workspace->public_id.'/agreements/'.$envelope->public_id.$suffix;
    }
}

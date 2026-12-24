<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery\Mail;

use App\Domain\Delivery\Mail\Jobs\SendOutboundMail;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\MailState;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Delivery\Mail\QueuedMailCheck;
use App\Domain\Delivery\Mail\RecipientDeliveryReader;
use App\Domain\Identity\Enums\WorkspaceRole;
use App\Domain\Identity\Models\WorkspaceMembership;
use App\Domain\Integration\SendRequests\SendRequest;
use App\Domain\Integration\SendRequests\SendRequestState;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\RecipientState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DocumentWorkspace;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/** A message that waited is asked about again before it goes out, and withdrawn when it is no longer for that address. */
final class QueuedMailCheckTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('mail.default', 'array');
        Queue::fake([SendOutboundMail::class]);
        $this->scenario = NativeApiScenario::create();
    }

    public function test_an_invitation_still_queued_when_the_address_is_corrected_never_reaches_the_old_one(): void
    {
        [$envelope, $buyer] = $this->invited();
        $wrong = $this->queued(MailKind::Invitation, $buyer->email, $buyer);
        $sender = DocumentWorkspace::memberOf($this->scenario->workspace, WorkspaceRole::Sender);

        $this->actingAs($sender)
            ->patchJson("/workspaces/{$this->scenario->workspace->public_id}/agreements/{$envelope->public_id}/recipients/{$buyer->public_id}/contact", [
                'name' => $buyer->name,
                'email' => 'buyer.fixed@example.test',
            ])
            ->assertOk()
            ->assertJsonPath('correction.reinvited', true);

        $right = OutboundMail::query()->where('to_email', 'buyer.fixed@example.test')->sole();
        $this->work($wrong);
        $this->work($right);

        $this->assertWithdrawn($wrong, QueuedMailCheck::ADDRESS_CHANGED);
        $this->assertSame(MailState::SentToProvider, $right->refresh()->state);
        $this->assertSame(['buyer.fixed@example.test'], $this->mailedTo());
    }

    #[DataProvider('signingKinds')]
    public function test_a_signing_message_is_sent_only_while_its_recipient_is_being_waited_on(MailKind $kind): void
    {
        [$envelope, $buyer] = $this->invited();

        $this->work($this->queued($kind, strtoupper($buyer->email), $buyer));
        $this->assertCount(1, $this->mailedTo());

        foreach ([
            fn () => $envelope->forceFill(['state' => EnvelopeState::Cancelled])->save(),
            fn () => $envelope->forceFill(['state' => EnvelopeState::Sent, 'expires_at' => now()->subMinute()])->save(),
            function () use ($envelope, $buyer): void {
                $envelope->forceFill(['expires_at' => null])->save();
                $buyer->forceFill(['state' => RecipientState::Signed])->save();
            },
        ] as $change) {
            $change();
            $mail = $this->queued($kind, $buyer->email, $buyer);
            $this->work($mail);
            $this->assertWithdrawn($mail, QueuedMailCheck::NOT_WAITING);
        }

        $this->assertCount(1, $this->mailedTo());
    }

    /** @return iterable<string, array{MailKind}> */
    public static function signingKinds(): iterable
    {
        yield 'invitation' => [MailKind::Invitation];
        yield 'reminder' => [MailKind::Reminder];
    }

    public function test_a_code_goes_only_to_the_address_the_recipient_has_now(): void
    {
        [, $buyer] = $this->invited();
        $context = ['recipient_name' => 'Buyer', 'sender_name' => 'Sender', 'agreement_title' => 'Example', 'otp_code' => '123456', 'expires_at' => now()->addMinutes(10)->toIso8601String()];
        $current = $this->queued(MailKind::Otp, $buyer->email, $buyer, $context);
        $this->work($current);
        $this->assertSame(MailState::SentToProvider, $current->refresh()->state);

        $late = $this->queued(MailKind::Otp, $buyer->email, $buyer, $context);
        $buyer->forceFill(['email' => 'buyer.fixed@example.test'])->save();
        $this->work($late);

        $this->assertWithdrawn($late, QueuedMailCheck::ADDRESS_CHANGED);
        $this->assertNull($late->context['otp_code']);
    }

    public function test_a_send_request_is_told_only_to_people_who_may_still_act_on_it(): void
    {
        $admin = $this->member(WorkspaceRole::Admin);
        $requester = $this->member(WorkspaceRole::Sender);
        $demoted = $this->member(WorkspaceRole::Admin);
        $gone = $this->member(WorkspaceRole::Owner);
        $request = $this->sendRequest($requester);
        $mails = array_map(fn (User $user): OutboundMail => $this->queued(MailKind::SendRequest, $user->email, $request, ['recipient_name' => 'Member', 'sender_name' => 'Workspace', 'agreement_title' => 'Example', 'action_url' => 'https://esign.example.test/agreements/1', 'actor_name' => 'An agent']), [$admin, $requester, $demoted, $gone]);

        WorkspaceMembership::query()->where('user_id', $demoted->getKey())->update(['role' => WorkspaceRole::Sender->value]);
        WorkspaceMembership::query()->where('user_id', $gone->getKey())->delete();
        array_map($this->work(...), $mails);

        $this->assertSame([$admin->email, $requester->email], $this->mailedTo());
        $this->assertWithdrawn($mails[2], QueuedMailCheck::NOT_IN_AUDIENCE);
        $this->assertWithdrawn($mails[3], QueuedMailCheck::NOT_IN_AUDIENCE);
    }

    public function test_a_send_request_that_was_settled_or_ran_out_is_not_announced(): void
    {
        $admin = $this->member(WorkspaceRole::Admin);
        $declined = $this->sendRequest($admin, ['state' => SendRequestState::Declined, 'pending_envelope_id' => null]);
        $expired = $this->sendRequest($admin, ['expires_at' => now()->subMinute()]);

        foreach ([$declined, $expired] as $request) {
            $mail = $this->queued(MailKind::SendRequest, $admin->email, $request);
            $this->work($mail);
            $this->assertWithdrawn($mail, QueuedMailCheck::REQUEST_CLOSED);
        }
    }

    public function test_a_failure_notice_goes_only_to_someone_who_is_still_an_owner(): void
    {
        [$envelope] = $this->invited();
        [$owner, $former] = [$this->member(WorkspaceRole::Owner), $this->member(WorkspaceRole::Owner)];
        $context = ['recipient_name' => 'Owner', 'agreement_title' => 'Example', 'failure_summary' => 'It failed.', 'reference' => 'envelope 1'];
        [$kept, $dropped] = [$this->queued(MailKind::AdminFailure, $owner->email, $envelope, $context), $this->queued(MailKind::AdminFailure, $former->email, $envelope, $context)];

        WorkspaceMembership::query()->where('user_id', $former->getKey())->update(['role' => WorkspaceRole::Admin->value]);
        $this->work($kept);
        $this->work($dropped);

        $this->assertSame([$owner->email], $this->mailedTo());
        $this->assertWithdrawn($dropped, QueuedMailCheck::NOT_IN_AUDIENCE);
    }

    public function test_how_an_agreement_ended_is_told_to_its_parties_whatever_its_state(): void
    {
        [$envelope, $buyer] = $this->invited();
        $envelope->forceFill(['state' => EnvelopeState::Cancelled])->save();
        $mail = $this->queued(MailKind::Cancelled, $buyer->email, $envelope, ['recipient_name' => 'Buyer', 'sender_name' => 'Sender', 'agreement_title' => 'Example', 'actor_name' => 'Sender']);

        $this->work($mail);

        $this->assertSame(MailState::SentToProvider, $mail->refresh()->state);
    }

    public function test_a_withdrawn_message_does_not_ask_the_sender_for_anything(): void
    {
        [$envelope, $buyer] = $this->invited();
        $this->work($this->queued(MailKind::Invitation, 'earlier@example.test', $buyer));

        $delivery = $this->app->make(RecipientDeliveryReader::class)->forEnvelope($envelope)[$buyer->public_id];

        $this->assertSame('withdrawn', $delivery->toArray()['state']);
        $this->assertFalse($delivery->needsAttention);
        $this->assertFalse(MailState::Withdrawn->meansMailboxAccepted());
    }

    /** @return array{Envelope, EnvelopeRecipient} */
    private function invited(): array
    {
        $envelope = $this->scenario->signing->sent();
        $buyer = $this->scenario->signing->recipient($envelope, 'buyer');
        $buyer->forceFill(['invited_at' => now()])->save();
        OutboundMail::query()->delete();

        return [$envelope->refresh(), $buyer->refresh()];
    }

    private function member(WorkspaceRole $role): User
    {
        return DocumentWorkspace::memberOf($this->scenario->workspace, $role);
    }

    /** @param  array<string, mixed>  $with */
    private function sendRequest(User $requester, array $with = []): SendRequest
    {
        $envelope = $this->scenario->signing->sent();
        OutboundMail::query()->delete();
        $request = (new SendRequest)->forceFill($with + [
            'workspace_id' => $this->scenario->workspace->getKey(),
            'envelope_id' => $envelope->getKey(),
            'pending_envelope_id' => $envelope->getKey(),
            'state' => SendRequestState::Pending,
            'content_sha256' => str_repeat('a', 64),
            'envelope_version' => 1,
            'requested_via' => SendRequest::VIA_REST,
            'requested_by_user_id' => $requester->getKey(),
            'requested_at' => CarbonImmutable::now(),
            'expires_at' => CarbonImmutable::now()->addDay(),
        ]);
        $request->save();

        return $request;
    }

    /** @param  array<string, mixed>|null  $context */
    private function queued(MailKind $kind, string $to, Model $related, ?array $context = null): OutboundMail
    {
        return OutboundMail::factory()->create([
            'workspace_id' => $this->scenario->workspace->getKey(),
            'kind' => $kind,
            'to_email' => $to,
            'related_type' => $related->getMorphClass(),
            'related_id' => (string) $related->getKey(),
        ] + ($context === null ? [] : ['context' => $context]));
    }

    private function work(OutboundMail $mail): void
    {
        $this->app->call([new SendOutboundMail($mail->public_id), 'handle']);
    }

    private function assertWithdrawn(OutboundMail $mail, string $reason): void
    {
        $mail->refresh();
        $this->assertSame(MailState::Withdrawn, $mail->state);
        $this->assertSame(0, $mail->attempts);
        if (in_array($mail->kind, [MailKind::Invitation, MailKind::Reminder], true)) {
            $this->assertNull($mail->context['action_url']);
        }
        $this->assertSame(['reason' => $reason], $mail->events()->where('event', 'withdrawn')->sole()->payload);
    }

    /** @return list<string> */
    private function mailedTo(): array
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return array_values($transport->messages()->map(fn ($sent): string => $sent->getEnvelope()->getRecipients()[0]->getAddress())->all());
    }
}

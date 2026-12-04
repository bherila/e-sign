<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery\Events;

use App\Domain\Delivery\Events\DeliveryEnvelopeEventSink;
use App\Domain\Delivery\Events\DownloadUrlMinter;
use App\Domain\Delivery\Events\RecipientBouncePublisher;
use App\Domain\Delivery\Events\SigningUrlMinter;
use App\Domain\Delivery\Mail\Feedback\BounceReport;
use App\Domain\Delivery\Mail\Feedback\MailFeedbackRecorder;
use App\Domain\Delivery\Mail\Feedback\SesEventMapper;
use App\Domain\Delivery\Mail\Jobs\SendOutboundMail;
use App\Domain\Delivery\Mail\MailEventSource;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\MailState;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Delivery\Webhooks\Jobs\DispatchOutboxEvent;
use App\Domain\Delivery\Webhooks\Models\OutboxEvent;
use App\Domain\Signing\Contracts\AnchorResolution;
use App\Domain\Signing\Envelopes\EnvelopeStateMachine;
use App\Domain\Signing\Models\Envelope;
use App\Http\Requests\Mail\BrevoWebhookRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeDownloadUrlMinter;
use Tests\Support\FakeSigningUrlMinter;
use Tests\Support\SigningScenario;
use Tests\TestCase;

/**
 * `signing_request.recipient.email_bounced`: a provider's bounce report on a signing
 * invitation or reminder becomes a webhook event a sender's system can act on.
 *
 * Driven through the real Brevo endpoint and the real recorder, against invitations the real
 * state machine wrote, so the link from a provider's Message-ID back to an envelope recipient
 * is exercised end to end rather than assumed.
 */
class RecipientBounceEventTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'brevo-webhook-token-for-tests-only';

    private SigningScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([SendOutboundMail::class, DispatchOutboxEvent::class]);

        $this->scenario = SigningScenario::create();
        $this->app->instance(SigningUrlMinter::class, new FakeSigningUrlMinter);
        $this->app->instance(DownloadUrlMinter::class, new FakeDownloadUrlMinter);

        config()->set('esign.mail.brevo_webhook_token', self::TOKEN);
    }

    public function test_a_hard_bounce_on_an_invitation_publishes_the_upstream_shape(): void
    {
        [$envelope, $invitation] = $this->sentInvitation();

        $this->deliver($this->event('hardBounce', $invitation->message_id, reason: 'Recipient address rejected: user unknown'))
            ->assertOk();

        $event = $this->onlyBounceEvent();
        $data = $event->payload;

        $this->assertSame(RecipientBouncePublisher::EVENT, $event->event_name);
        $this->assertSame($envelope->public_id, $data['signing_request']['id']);
        $this->assertSame($envelope->title, $data['signing_request']['name']);
        $this->assertSame($this->scenario->workspace->public_id, $data['workspace']['id']);
        $this->assertSame($this->scenario->workspace->name, $data['workspace']['name']);

        $this->assertSame('buyer@example.test', $data['recipient']['email']);
        $this->assertSame('Signer', $data['recipient']['designation']);
        $this->assertSame(1, $data['recipient']['order']);
        $this->assertSame([$data['recipient']], $data['recipients']);

        // assertEquals: the stored payload is a JSON column, and MySQL hands its keys back in
        // its own order. The wire body below is the exact bytes, compared the same way.
        $this->assertEquals([
            'type' => 'hard',
            'sub_type' => null,
            'message' => 'Recipient address rejected: user unknown',
            'will_retry' => false,
        ], $data['bounce']);

        // The envelope id, the event name and the wire body agree.
        $body = json_decode($event->canonical_body, true);
        $this->assertSame(RecipientBouncePublisher::EVENT, $body['type']);
        $this->assertEquals($data, $body['data']);
        $this->assertSame(['type', 'sub_type', 'message', 'will_retry'], array_keys($body['data']['bounce']));
        $this->assertSame('2026-01-01T00:00:00Z', $body['created_at']);
    }

    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function brevoBounces(): array
    {
        return [
            'hardBounce' => ['hardBounce', 'hard', null],
            'softBounce' => ['softBounce', 'soft', null],
            'invalid_email' => ['invalid_email', 'hard', 'invalid_email'],
            'blocked' => ['blocked', 'hard', 'blocked'],
            'error' => ['error', 'soft', 'error'],
        ];
    }

    #[DataProvider('brevoBounces')]
    public function test_every_brevo_bounce_is_classified(string $brevoEvent, string $type, ?string $subType): void
    {
        [, $invitation] = $this->sentInvitation();

        $this->deliver($this->event($brevoEvent, $invitation->message_id))->assertOk();

        $bounce = $this->onlyBounceEvent()->payload['bounce'];
        $this->assertSame($type, $bounce['type']);
        $this->assertSame($subType, $bounce['sub_type']);
        $this->assertNull($bounce['message']);
    }

    public function test_a_soft_then_a_hard_bounce_are_two_events_and_a_provider_retry_is_not_a_third(): void
    {
        [, $invitation] = $this->sentInvitation();

        $this->deliver($this->event('softBounce', $invitation->message_id, at: 1_767_225_600))->assertOk();
        $this->deliver($this->event('hardBounce', $invitation->message_id, at: 1_767_229_200))->assertOk();
        // Brevo redelivers the hard bounce: same message, same event, same instant.
        $this->deliver($this->event('hardBounce', $invitation->message_id, at: 1_767_229_200))->assertOk();

        $types = $this->bounceEvents()->map(fn (OutboxEvent $event): string => $event->payload['bounce']['type'])->all();

        $this->assertSame(['soft', 'hard'], $types);
        $this->assertSame(MailState::Bounced, $invitation->fresh()?->state);
        // Each report is still on the mail's own log, the retry included.
        $this->assertSame(3, $invitation->events()->where('source', MailEventSource::Brevo->value)->count());
    }

    public function test_a_bounce_on_a_reminder_is_published_too(): void
    {
        [$envelope, $invitation] = $this->sentInvitation();
        $recipient = $this->scenario->recipient($envelope, 'buyer');

        $reminder = OutboundMail::factory()->sentToProvider('reminder-1@mail.example.test')->create([
            'workspace_id' => $envelope->workspace_id,
            'kind' => MailKind::Reminder,
            'to_email' => $invitation->to_email,
            'related_type' => $recipient->getMorphClass(),
            'related_id' => (string) $recipient->getKey(),
        ]);

        $this->deliver($this->event('softBounce', $reminder->message_id))->assertOk();

        $this->assertSame($recipient->public_id, $this->onlyBounceEvent()->payload['recipient']['id']);
    }

    public function test_a_delivered_or_a_complaint_publishes_nothing(): void
    {
        [, $invitation] = $this->sentInvitation();

        $this->deliver($this->event('delivered', $invitation->message_id))->assertOk();
        $this->deliver($this->event('spam', $invitation->message_id, at: 1_767_229_200))->assertOk();
        $this->deliver($this->event('deferred', $invitation->message_id, at: 1_767_232_800))->assertOk();

        $this->assertCount(0, $this->bounceEvents());
    }

    public function test_a_bounce_on_a_message_that_asks_nothing_of_a_recipient_publishes_nothing(): void
    {
        [$envelope] = $this->sentInvitation();

        $notice = OutboundMail::factory()->sentToProvider('cancelled-1@mail.example.test')->create([
            'workspace_id' => $envelope->workspace_id,
            'kind' => MailKind::Cancelled,
            'to_email' => 'buyer@example.test',
            'related_type' => $envelope->getMorphClass(),
            'related_id' => (string) $envelope->getKey(),
        ]);

        $this->deliver($this->event('hardBounce', $notice->message_id))->assertOk();

        $this->assertCount(0, $this->bounceEvents());
        $this->assertSame(MailState::Bounced, $notice->fresh()?->state);
    }

    public function test_a_bounce_for_an_address_the_recipient_no_longer_has_publishes_nothing(): void
    {
        [$envelope, $invitation] = $this->sentInvitation();

        // The address was corrected after this invitation went out.
        $this->scenario->recipient($envelope, 'buyer')->forceFill(['email' => 'buyer.corrected@example.test'])->save();

        $this->deliver($this->event('hardBounce', $invitation->message_id))->assertOk();

        $this->assertCount(0, $this->bounceEvents());
        $this->assertSame(MailState::Bounced, $invitation->fresh()?->state);
    }

    public function test_the_bounce_message_is_cleaned_and_bounded(): void
    {
        [, $invitation] = $this->sentInvitation();

        $reason = "550\r\n5.1.1\t<b>no such user</b>\u{200B}\u{2028}".str_repeat('mailbox full ', 60);

        $this->deliver($this->event('hardBounce', $invitation->message_id, reason: $reason))->assertOk();

        $message = $this->onlyBounceEvent()->payload['bounce']['message'];

        $this->assertIsString($message);
        // Kept as text, markup included: a receiver must not render it as HTML.
        $this->assertStringStartsWith('550 5.1.1 <b>no such user</b> mailbox full', $message);
        $this->assertLessThanOrEqual(BounceReport::MESSAGE_LIMIT, mb_strlen($message));
        $this->assertGreaterThan(400, mb_strlen($message));
        $this->assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $message);
    }

    public function test_an_address_in_the_bounce_message_is_redacted_where_it_is_stored_and_published(): void
    {
        [, $invitation] = $this->sentInvitation();

        $this->deliver($this->event('hardBounce', $invitation->message_id, reason: 'forwarding to relay.target@elsewhere.test failed'))->assertOk();

        $this->assertSame('forwarding to [address] failed', $this->onlyBounceEvent()->payload['bounce']['message']);
        $stored = json_encode($invitation->events()->where('source', MailEventSource::Brevo->value)->sole()->payload);
        $this->assertIsString($stored);
        $this->assertStringNotContainsString('relay.target@elsewhere.test', $stored);
    }

    public function test_an_address_that_crosses_the_length_limit_is_redacted_whole_not_cut_first(): void
    {
        [, $invitation] = $this->sentInvitation();

        // Cut first, this would leave `relay.target@elsewhe`, which no redaction pattern knows.
        $reason = str_repeat('x ', 240).'relay.target@elsewhere.test';

        $this->deliver($this->event('hardBounce', $invitation->message_id, reason: $reason))->assertOk();

        $message = $this->onlyBounceEvent()->payload['bounce']['message'];

        $this->assertIsString($message);
        $this->assertStringNotContainsString('relay.target', $message);
        $this->assertStringEndsWith('[address]', $message);
        $stored = json_encode($invitation->events()->where('source', MailEventSource::Brevo->value)->sole()->payload['bounce_report']);
        $this->assertIsString($stored);
        $this->assertStringNotContainsString('relay.target', $stored);
    }

    public function test_a_late_bounce_for_an_erased_recipient_publishes_nothing(): void
    {
        [$envelope, $invitation] = $this->sentInvitation();

        // What RecipientEraser leaves behind: the recipient and the message both carry the
        // same tombstone, so the addresses still compare equal.
        $tombstone = 'erased-tombstone@erased.invalid';
        $this->scenario->recipient($envelope, 'buyer')->forceFill([
            'email' => $tombstone,
            'identity_snapshot' => ['erased' => true, 'erased_at' => Carbon::now()->toIso8601String()],
        ])->save();
        $invitation->forceFill(['to_email' => $tombstone])->save();

        $this->deliver($this->event('hardBounce', $invitation->message_id))->assertOk();

        $this->assertCount(0, $this->bounceEvents());
    }

    public function test_a_blank_reason_is_null(): void
    {
        [, $invitation] = $this->sentInvitation();

        $this->deliver($this->event('hardBounce', $invitation->message_id, reason: " \r\n\u{200B} "))->assertOk();

        $this->assertNull($this->onlyBounceEvent()->payload['bounce']['message']);
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string, string|null, string|null}>
     */
    public static function sesBounces(): array
    {
        return [
            'permanent' => ['Bounce', ['bounce' => ['bounceType' => 'Permanent', 'bounceSubType' => 'NoEmail',
                'bouncedRecipients' => [['diagnosticCode' => 'smtp; 550 5.1.1 user unknown']]]], 'hard', 'NoEmail', 'smtp; 550 5.1.1 user unknown'],
            'transient' => ['Bounce', ['bounce' => ['bounceType' => 'Transient', 'bounceSubType' => 'MailboxFull']], 'soft', 'MailboxFull', null],
            'undetermined' => ['Bounce', ['bounce' => ['bounceType' => 'Undetermined']], 'soft', null, null],
            'reject' => ['Reject', ['reject' => ['reason' => 'Bad content']], 'hard', 'Reject', 'Bad content'],
            'rendering failure' => ['Rendering Failure', ['failure' => ['errorMessage' => 'Missing variable']], 'soft', 'RenderingFailure', 'Missing variable'],
        ];
    }

    /**
     * @param  array<string, mixed>  $message
     */
    #[DataProvider('sesBounces')]
    public function test_ses_bounces_are_classified(string $type, array $message, string $expected, ?string $subType, ?string $text): void
    {
        $report = (new SesEventMapper)->bounceReport($type, $message);

        $this->assertNotNull($report);
        $this->assertSame($expected, $report->type);
        $this->assertSame($subType, $report->subType);
        $this->assertSame($text, $report->message);
    }

    public function test_ses_feedback_that_is_not_a_bounce_has_no_report(): void
    {
        $this->assertNull((new SesEventMapper)->bounceReport('Delivery', ['delivery' => []]));
        $this->assertNull((new SesEventMapper)->bounceReport('Complaint', ['complaint' => []]));
    }

    public function test_a_report_passed_with_a_state_that_is_not_bounced_is_ignored(): void
    {
        [, $invitation] = $this->sentInvitation();

        $this->app->make(MailFeedbackRecorder::class)->record(
            source: MailEventSource::Ses,
            event: 'Delivery',
            messageId: $invitation->message_id,
            state: MailState::Delivered,
            occurredAt: Carbon::now(),
            bounce: BounceReport::hard(),
        );

        $this->assertCount(0, $this->bounceEvents());
    }

    /**
     * @return array{Envelope, OutboundMail}
     */
    private function sentInvitation(): array
    {
        $envelope = $this->scenario->preparedDraft();

        (new EnvelopeStateMachine(
            $this->app->make(DeliveryEnvelopeEventSink::class),
            $this->scenario->assurance,
            $this->app->make(AnchorResolution::class),
        ))->send($envelope);

        $invitation = OutboundMail::query()
            ->where('kind', MailKind::Invitation->value)
            ->where('to_email', 'buyer@example.test')
            ->sole();

        $invitation->markSentToProvider('brevo', 'invitation-'.$invitation->id.'@mail.example.test');

        return [$envelope->refresh(), $invitation->refresh()];
    }

    /**
     * @return Collection<int, OutboxEvent>
     */
    private function bounceEvents(): Collection
    {
        return OutboxEvent::query()->where('event_name', RecipientBouncePublisher::EVENT)->orderBy('id')->get();
    }

    private function onlyBounceEvent(): OutboxEvent
    {
        $events = $this->bounceEvents();
        $this->assertCount(1, $events);

        return $events->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function deliver(array $payload): TestResponse
    {
        return $this->withHeader(BrevoWebhookRequest::TOKEN_HEADER, self::TOKEN)
            ->postJson('/webhooks/mail/brevo', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function event(string $name, ?string $messageId, int $at = 1_767_225_600, ?string $reason = null): array
    {
        return array_filter([
            'event' => $name,
            'message-id' => $messageId,
            'ts_event' => $at,
            'reason' => $reason,
        ], static fn (mixed $value): bool => $value !== null);
    }
}

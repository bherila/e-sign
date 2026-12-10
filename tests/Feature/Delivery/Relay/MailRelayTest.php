<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery\Relay;

use App\Domain\Delivery\Events\DeliveryEnvelopeEventSink;
use App\Domain\Delivery\Events\DownloadUrlMinter;
use App\Domain\Delivery\Events\Jobs\ScheduleEnvelopeMail;
use App\Domain\Delivery\Events\SigningUrlMinter;
use App\Domain\Delivery\Mail\Jobs\SendOutboundMail;
use App\Domain\Delivery\Mail\MailKind;
use App\Domain\Delivery\Mail\MailOutbox;
use App\Domain\Delivery\Mail\MailRecipient;
use App\Domain\Delivery\Mail\MailState;
use App\Domain\Delivery\Mail\Models\OutboundMail;
use App\Domain\Delivery\Mail\OutboundMailSender;
use App\Domain\Delivery\Relay\DeliveryRelay;
use App\Domain\Delivery\Webhooks\Jobs\DispatchOutboxEvent;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Signing\Contracts\AnchorResolution;
use App\Domain\Signing\Envelopes\EnvelopeStateMachine;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeDownloadUrlMinter;
use Tests\Support\FakeSigningUrlMinter;
use Tests\Support\SigningScenario;
use Tests\Support\SyntheticMailContext;
use Tests\TestCase;

/**
 * The mail half of the relay: a committed message, or a committed envelope event that owes
 * messages, is eventually handed to a transport even when the job that should have done it
 * never reached the queue.
 *
 * Mail has no undo, so the second half of every test is the same: whatever ran twice — the
 * relay and a late fast-path job, or two relays — wrote and sent each message once.
 */
class MailRelayTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, true> */
    private array $ran = [];

    private SigningScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->scenario = SigningScenario::create();
        $this->app->instance(SigningUrlMinter::class, new FakeSigningUrlMinter);
        $this->app->instance(DownloadUrlMinter::class, new FakeDownloadUrlMinter);
    }

    public function test_a_message_whose_send_job_never_reached_the_queue_is_sent_by_the_relay(): void
    {
        $mail = $this->enqueue('avery@counterparty.test');

        // The process died after the commit and before the after-commit dispatch.
        $this->dropQueuedJobs();

        $this->relay();
        Queue::assertNotPushed(SendOutboundMail::class);

        $this->travel(10)->minutes();
        $this->relay();
        $this->drain();

        $this->assertSame(MailState::SentToProvider, $mail->refresh()->state);
        $this->assertSame(1, $mail->attempts);

        // Once sent, there is nothing left for a later pass.
        $this->travel(10)->minutes();
        $this->relay();
        $this->drain();
        $this->assertSame(1, $mail->refresh()->attempts);
    }

    public function test_a_message_the_relay_sent_is_not_sent_again_by_the_late_original_job(): void
    {
        $mail = $this->enqueue('avery@counterparty.test');
        [$original] = $this->takeQueued(SendOutboundMail::class);

        $this->travel(10)->minutes();
        $this->relay();
        $this->drain();

        $this->assertSame(MailState::SentToProvider, $mail->refresh()->state);

        $this->app->call([$original, 'handle']);

        $this->assertSame(1, $mail->refresh()->attempts);
    }

    public function test_a_message_whose_worker_died_mid_send_is_sent_once_its_claim_runs_out(): void
    {
        $mail = $this->enqueue('avery@counterparty.test');
        $this->dropQueuedJobs();

        // A worker took the message and died before recording anything.
        $this->assertTrue($mail->claimForSending());

        $this->travel(2)->minutes();
        $this->relay();
        Queue::assertNotPushed(SendOutboundMail::class);

        $this->travel(10)->minutes();
        $this->relay();
        $this->drain();

        $this->assertSame(MailState::SentToProvider, $mail->refresh()->state);
    }

    public function test_a_stalled_worker_giving_its_claim_back_leaves_its_replacements_claim_alone(): void
    {
        $mail = $this->enqueue('avery@counterparty.test');
        $this->dropQueuedJobs();

        // Worker A claims, then stalls past its lease.
        $stalled = OutboundMail::query()->findOrFail($mail->getKey());
        $this->assertTrue($stalled->claimForSending());
        $this->travel(10)->minutes();

        // Worker B, dispatched by the relay, takes the row over.
        $replacement = OutboundMail::query()->findOrFail($mail->getKey());
        $this->assertTrue($replacement->claimForSending());

        // A resumes, fails, and gives back the claim it no longer holds.
        $stalled->releaseClaim(30);

        $row = $mail->refresh();
        $this->assertNotNull($row->claimed_at);
        $this->assertTrue($row->claimed_at->equalTo($replacement->claimed_at));
        $this->assertFalse(OutboundMail::query()->findOrFail($mail->getKey())->claimForSending());

        // B's own release still works.
        $replacement->releaseClaim(30);
        $this->assertNull($mail->refresh()->claimed_at);
    }

    public function test_a_stalled_worker_that_sends_after_being_replaced_leaves_the_replacements_outcome(): void
    {
        $mail = $this->enqueue('avery@counterparty.test');
        $this->dropQueuedJobs();

        // Worker A claims, then stalls past its lease.
        $stalled = OutboundMail::query()->findOrFail($mail->getKey());
        $this->assertTrue($stalled->claimForSending());
        $this->travel(10)->minutes();

        // Worker B takes over, sends, and the provider reports the delivery.
        $replacement = OutboundMail::query()->findOrFail($mail->getKey());
        $this->assertTrue($replacement->claimForSending());
        $this->assertTrue($replacement->markSentToProvider('smtp', 'replacement@mail.example.test'));
        $this->assertTrue($replacement->applyFeedbackState(MailState::Delivered));

        // A resumes and its own send succeeds, or fails: neither is recorded over B's.
        $this->assertFalse($stalled->markSentToProvider('smtp', 'stalled@mail.example.test'));
        $this->assertFalse($stalled->recordAttemptFailure('smtp', 'Synthetic transport error'));

        $row = $mail->refresh();
        $this->assertSame(MailState::Delivered, $row->state);
        $this->assertSame('replacement@mail.example.test', $row->message_id);
        $this->assertNull($row->last_error);
        // The stale model now reads what the row holds.
        $this->assertSame(MailState::Delivered, $stalled->state);
    }

    public function test_a_stalled_worker_records_no_event_for_an_outcome_it_could_not_settle(): void
    {
        $mail = $this->enqueue('avery@counterparty.test');
        $this->dropQueuedJobs();

        $stalled = OutboundMail::query()->findOrFail($mail->getKey());
        $this->assertTrue($stalled->claimForSending());
        $this->travel(10)->minutes();

        Mail::fake();
        $replacement = OutboundMail::query()->findOrFail($mail->getKey());
        $this->assertTrue($replacement->claimForSending());
        $this->app->make(OutboundMailSender::class)->send($replacement);

        $events = fn (): int => DB::table('outbound_mail_events')
            ->where('outbound_mail_id', $mail->getKey())
            ->where('event', 'sent_to_provider')
            ->count();
        $this->assertSame(1, $events());

        // A resumes and sends: no second hand-over is recorded.
        $this->app->make(OutboundMailSender::class)->send($stalled);

        $this->assertSame(1, $events());
        $this->assertSame(MailState::SentToProvider, $mail->refresh()->state);
    }

    public function test_a_stalled_worker_whose_failure_is_refused_still_releases_only_its_own_claim(): void
    {
        $mail = $this->enqueue('avery@counterparty.test');
        $this->dropQueuedJobs();

        $stalled = OutboundMail::query()->findOrFail($mail->getKey());
        $this->assertTrue($stalled->claimForSending());
        $this->travel(10)->minutes();

        // B takes over and is still sending when A's transport throws.
        $replacement = OutboundMail::query()->findOrFail($mail->getKey());
        $this->assertTrue($replacement->claimForSending());

        // A's failure is refused, which reloads A's model with B's claim on it; the clean-up
        // that follows must still give back only A's own claim.
        $this->assertFalse($stalled->recordAttemptFailure('smtp', 'Synthetic transport error'));
        $stalled->releaseClaim(30);

        $row = $mail->refresh();
        $this->assertNotNull($row->claimed_at);
        $this->assertTrue($row->claimed_at->equalTo($replacement->claimed_at));
        $this->assertFalse(OutboundMail::query()->findOrFail($mail->getKey())->claimForSending());
    }

    public function test_a_job_that_runs_out_of_tries_leaves_a_message_a_replacement_is_sending(): void
    {
        $mail = $this->enqueue('avery@counterparty.test');
        $this->dropQueuedJobs();

        // A's last attempt: it claims, stalls past its lease, and B takes over.
        $stalled = OutboundMail::query()->findOrFail($mail->getKey());
        $this->assertTrue($stalled->claimForSending());
        $this->travel(10)->minutes();
        $replacement = OutboundMail::query()->findOrFail($mail->getKey());
        $this->assertTrue($replacement->claimForSending());

        // A throws, gives back nothing it still holds, and the queue gives up on A's job.
        $stalled->releaseClaim(30);
        (new SendOutboundMail($mail->public_id))->failed(new \RuntimeException('Synthetic transport error'));

        $this->assertSame(MailState::Queued, $mail->refresh()->state);
        $this->assertSame(0, DB::table('outbound_mail_events')->where('outbound_mail_id', $mail->getKey())->where('event', 'failed')->count());

        // B's send is recorded.
        $this->assertTrue($replacement->markSentToProvider('smtp', 'replacement@mail.example.test'));
        $this->assertSame(MailState::SentToProvider, $mail->refresh()->state);

        // With no live claim, a job that runs out of tries fails its message as before.
        $other = $this->enqueue('blake@counterparty.test');
        $this->dropQueuedJobs();
        (new SendOutboundMail($other->public_id))->failed(new \RuntimeException('Synthetic transport error'));
        $this->assertSame(MailState::Failed, $other->refresh()->state);
    }

    public function test_the_relay_gives_up_on_a_message_whose_attempts_are_used_up(): void
    {
        $mail = $this->enqueue('avery@counterparty.test');
        $this->dropQueuedJobs();
        config(['esign.delivery.relay.mail_attempt_ceiling' => 3]);

        // Three workers each claimed it and stopped without recording an outcome.
        DB::table('outbound_mails')->where('id', $mail->getKey())->update([
            'attempts' => 3,
            'claimed_at' => CarbonImmutable::now(),
            'lease_expires_at' => CarbonImmutable::now(),
        ]);
        $this->travel(10)->minutes();

        $report = app(DeliveryRelay::class)->run();

        $this->assertSame(0, $report->mailRedispatched);
        Queue::assertNotPushed(SendOutboundMail::class);
        $row = $mail->refresh();
        $this->assertSame(MailState::Failed, $row->state);
        $this->assertStringContainsString('Gave up after 3 send attempts', (string) $row->last_error);
        $this->assertSame(1, DB::table('outbound_mail_events')->where('outbound_mail_id', $mail->getKey())->where('event', 'failed')->count());
    }

    public function test_a_scheduling_job_queued_by_the_previous_release_still_writes_its_mail(): void
    {
        $envelope = $this->sentEnvelope();
        $floor = (int) OutboundMail::query()->max('id');

        $this->machine()->cancel($envelope, 'Superseded by a revised draft.');
        $this->dropQueuedJobs();

        // The shape the previous release queued: no intent.
        $this->app->call([new ScheduleEnvelopeMail($envelope->public_id, 'signing_request.cancelled'), 'handle']);

        $this->assertSame(2, OutboundMail::query()->where('id', '>', $floor)->count());
    }

    public function test_envelope_mail_whose_scheduling_job_never_reached_the_queue_is_written_by_the_relay(): void
    {
        $envelope = $this->sentEnvelope();
        $floor = (int) OutboundMail::query()->max('id');

        $this->machine()->cancel($envelope, 'Superseded by a revised draft.');

        // The cancellation committed; the job that writes its notices did not survive.
        $this->dropQueuedJobs();
        $this->assertSame(0, OutboundMail::query()->where('id', '>', $floor)->count());

        $this->travel(10)->minutes();
        $this->relay();
        $this->drain();

        $notices = OutboundMail::query()->where('id', '>', $floor)->get();

        $this->assertEqualsCanonicalizing(
            ['buyer@example.test', $this->scenario->user->email],
            $notices->pluck('to_email')->all(),
        );
        $this->assertTrue($notices->every(fn (OutboundMail $mail): bool => $mail->kind === MailKind::Cancelled));
        $this->assertTrue($notices->every(fn (OutboundMail $mail): bool => $mail->state === MailState::SentToProvider));

        // A second pass writes nothing more.
        $this->travel(10)->minutes();
        $this->relay();
        $this->drain();
        $this->assertSame(2, OutboundMail::query()->where('id', '>', $floor)->count());
    }

    public function test_a_late_scheduling_job_after_the_relay_wrote_the_notices_writes_nothing_more(): void
    {
        $envelope = $this->sentEnvelope();
        $floor = (int) OutboundMail::query()->max('id');

        $this->machine()->cancel($envelope, 'Superseded by a revised draft.');
        [$late] = $this->takeQueued(ScheduleEnvelopeMail::class);

        $this->travel(10)->minutes();
        $this->relay();
        $this->assertSame(2, OutboundMail::query()->where('id', '>', $floor)->count());

        // The original job turns up after all.
        $this->app->call([$late, 'handle']);
        $this->drain();

        $this->assertSame(2, OutboundMail::query()->where('id', '>', $floor)->count());
        $this->assertSame(0, OutboundMail::query()->where('state', MailState::Queued->value)->count());
    }

    public function test_two_relays_running_at_once_claim_disjoint_messages(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $local) {
            $this->enqueue($local.'@counterparty.test');
        }

        $this->dropQueuedJobs();
        $this->travel(10)->minutes();

        $a = $this->app->make(DeliveryRelay::class);
        $b = $this->app->make(DeliveryRelay::class);
        $now = CarbonImmutable::now();

        $seenByA = $a->strandedMailIds($now);
        $seenByB = $b->strandedMailIds($now);
        $this->assertCount(4, $seenByA);
        $this->assertSame($seenByA, $seenByB);

        $claimedByA = array_values(array_filter(array_slice($seenByA, 0, 2), fn (int $id): bool => $a->claimMail($id, $now)));
        $claimedByB = array_values(array_filter($seenByB, fn (int $id): bool => $b->claimMail($id, $now)));
        $claimedByA = [...$claimedByA, ...array_values(array_filter(array_slice($seenByA, 2), fn (int $id): bool => $a->claimMail($id, $now)))];

        $this->assertSame([], array_intersect($claimedByA, $claimedByB));
        $this->assertEqualsCanonicalizing($seenByA, [...$claimedByA, ...$claimedByB]);
        $this->assertSame([], $a->strandedMailIds($now));
    }

    public function test_the_relay_leaves_sent_mail_and_scheduled_notices_alone(): void
    {
        $envelope = $this->sentEnvelope();
        $this->machine()->cancel($envelope, 'Superseded by a revised draft.');
        $this->drain();
        $this->travel(10)->minutes();

        $before = $this->snapshotRows();
        $this->dropQueuedJobs();

        $this->artisan('esign:delivery:relay')
            ->expectsOutputToContain('Nothing to relay')
            ->assertSuccessful();

        $this->assertSame($before, $this->snapshotRows());
        Queue::assertNothingPushed();
    }

    private function enqueue(string $email): OutboundMail
    {
        return $this->app->make(MailOutbox::class)->enqueue(
            kind: MailKind::Invitation,
            recipient: new MailRecipient($email, 'Synthetic Counterparty'),
            context: SyntheticMailContext::for(MailKind::Invitation),
            workspace: Workspace::factory()->create(),
        );
    }

    private function sentEnvelope(): Envelope
    {
        $envelope = $this->scenario->preparedDraft();
        $this->machine()->send($envelope);
        $this->drain();

        return $envelope->refresh();
    }

    private function machine(): EnvelopeStateMachine
    {
        return new EnvelopeStateMachine(
            $this->app->make(DeliveryEnvelopeEventSink::class),
            $this->scenario->assurance,
            $this->app->make(AnchorResolution::class),
        );
    }

    private function relay(): void
    {
        $this->artisan('esign:delivery:relay')->assertSuccessful();
    }

    private function dropQueuedJobs(): void
    {
        Queue::fake();
        $this->ran = [];
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return list<T>
     */
    private function takeQueued(string $class): array
    {
        $jobs = [];

        foreach (Queue::pushed($class) as $job) {
            if (isset($this->ran[spl_object_id($job)])) {
                continue;
            }

            $this->ran[spl_object_id($job)] = true;
            $jobs[] = $job;
        }

        return $jobs;
    }

    /**
     * Run the queued jobs as a worker would. The scenario has no webhook endpoints, so
     * fan-out records the event as handled and reaches nobody.
     */
    private function drain(): void
    {
        do {
            $ran = 0;

            foreach ([DispatchOutboxEvent::class, ScheduleEnvelopeMail::class, SendOutboundMail::class] as $class) {
                foreach ($this->takeQueued($class) as $job) {
                    $this->app->call([$job, 'handle']);
                    $ran++;
                }
            }
        } while ($ran > 0);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshotRows(): array
    {
        return [
            'outbound_mails' => DB::table('outbound_mails')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
        ];
    }
}

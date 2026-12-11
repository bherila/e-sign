<?php

declare(strict_types=1);

namespace Tests\Feature\Evidence;

use App\Domain\Delivery\Events\Models\EnvelopeMailIntent;
use App\Domain\Delivery\Webhooks\Models\OutboxEvent;
use App\Domain\Evidence\Finalization\AbandonedAttempts;
use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\ExecutedDocumentRenderer;
use App\Domain\Evidence\Finalization\FinalizationRun;
use App\Domain\Evidence\Finalization\FinalizationRunState;
use App\Domain\Evidence\Finalization\Jobs\FinalizeEnvelope;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Preparation\Assembly\AssembledDocument;
use App\Domain\Preparation\Contracts\PdfAssembler;
use App\Domain\Signing\Contracts\EnvelopeEventSink;
use App\Domain\Signing\Envelopes\EnvelopeEvent;
use App\Domain\Signing\Envelopes\EnvelopeState;
use Carbon\CarbonImmutable;
use Fiber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FinalizationScenario;
use Tests\Support\RecordingArtifactStore;
use Tests\TestCase;

/**
 * A finalization that keeps dying is failed visibly instead of retried forever (issue #299).
 *
 * Running the worker out of memory, killing it, or reaching the job's timeout ends an attempt
 * without a result: nothing is thrown, so nothing marks the envelope failed, and the only trace
 * is a `finalization_runs` row that never finished. `esign:finalization:resume` used to send
 * such an envelope back into the same exhaustion every ten minutes, indefinitely.
 *
 * A killed worker is simulated with a Fiber that is suspended mid-render and never resumed: the
 * real finalizer gets exactly as far as a process that died there would, and then simply stops.
 */
class FinalizationAttemptsBoundTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<Fiber<mixed, mixed, mixed, mixed>> Attempts that died, kept so they are not unwound mid-test. */
    private array $dead = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('esign.finalization.resume_after_minutes', 10);
        config()->set('esign.finalization.max_abandoned_attempts', 3);
    }

    public function test_attempts_that_keep_dying_end_in_finalization_failed_once_and_are_not_dispatched_again(): void
    {
        $scenario = FinalizationScenario::signed();
        Queue::fake([FinalizeEnvelope::class]);

        // The trigger's own attempt dies.
        $this->attemptThatDies($scenario);

        // Every sweep that re-dispatches is followed by a worker that picks the job up and dies.
        for ($sweep = 0; $sweep < 6; $sweep++) {
            $this->travel(11)->minutes();

            $before = Queue::pushed(FinalizeEnvelope::class)->count();
            $this->artisan('esign:finalization:resume')->assertSuccessful();

            if (Queue::pushed(FinalizeEnvelope::class)->count() > $before) {
                $this->attemptThatDies($scenario);
            }
        }

        $envelope = $scenario->envelope->refresh();
        $this->assertSame(EnvelopeState::FinalizationFailed, $envelope->state);
        $this->assertStringStartsWith(AbandonedAttempts::REASON.':', (string) $envelope->finalization_failure_reason);

        // Three attempts in all: the trigger's and two re-dispatches. None after the bound.
        $this->assertCount(2, Queue::pushed(FinalizeEnvelope::class));
        $this->assertSame(3, FinalizationRun::query()->count());

        // One failure publication, carrying the reason, through the state machine's sink.
        $failures = array_values(array_filter(
            $scenario->signing->sink->recorded,
            static fn (array $entry): bool => $entry['event'] === EnvelopeEvent::FinalizationFailed,
        ));
        $this->assertCount(1, $failures);
        $this->assertSame($envelope->finalization_failure_reason, $failures[0]['payload']['reason']);

        // Every dead attempt is closed out on its own row, so the record says what happened.
        foreach (FinalizationRun::query()->get() as $run) {
            $this->assertSame(FinalizationRunState::Failed, $run->state);
            $this->assertNotNull($run->finished_at);
            $this->assertStringContainsString('ended without a result', (string) $run->error);
        }

        $this->assertSame(0, Artifact::query()->count());
    }

    /**
     * The same transition as any other finalization failure, so the same three consumers see it:
     * the audit trail, the webhook outbox, and the owners' alert.
     */
    public function test_the_failure_reaches_the_audit_trail_webhooks_and_owner_mail_once(): void
    {
        $scenario = FinalizationScenario::signed();
        Queue::fake([FinalizeEnvelope::class]);

        // The container's own sink from here on, not the scenario's recording double.
        app()->forgetInstance(EnvelopeEventSink::class);

        config()->set('esign.finalization.max_abandoned_attempts', 1);
        $this->attemptThatDies($scenario);

        $this->travel(11)->minutes();
        $this->artisan('esign:finalization:resume')
            ->expectsOutputToContain('finalization_failed')
            ->assertSuccessful();

        $this->travel(11)->minutes();
        $this->artisan('esign:finalization:resume')->assertSuccessful();

        $envelope = $scenario->envelope->refresh();
        $this->assertSame(EnvelopeState::FinalizationFailed, $envelope->state);
        Queue::assertNotPushed(FinalizeEnvelope::class);

        $event = EnvelopeEvent::FinalizationFailed->value;

        $audit = AuditEvent::query()->where('action', $event)->sole();
        $this->assertSame($envelope->finalization_failure_reason, $audit->payload['reason'] ?? null);
        $this->assertStringStartsWith(AbandonedAttempts::REASON.':', (string) ($audit->payload['reason'] ?? ''));

        $this->assertSame(1, OutboxEvent::query()->where('event_name', $event)->count());
        $this->assertSame(1, EnvelopeMailIntent::query()->where('event_name', $event)->count());
    }

    public function test_a_completion_after_earlier_crashes_still_completes(): void
    {
        $scenario = FinalizationScenario::signed();
        Queue::fake([FinalizeEnvelope::class]);

        $this->attemptThatDies($scenario);
        $this->travel(11)->minutes();
        $this->artisan('esign:finalization:resume')->assertSuccessful();
        $this->attemptThatDies($scenario);

        // Two dead attempts, one under the bound: the sweep still re-dispatches, and that
        // attempt runs to completion.
        $this->travel(11)->minutes();
        $this->artisan('esign:finalization:resume')->assertSuccessful();
        $this->assertCount(2, Queue::pushed(FinalizeEnvelope::class));

        $run = $scenario->finalizer()->finalize($scenario->envelope->refresh());

        $this->assertSame(FinalizationRunState::Published, $run->state);
        $this->assertSame(3, $run->generation);
        $this->assertSame(EnvelopeState::Completed, $scenario->envelope->refresh()->state);

        // Nothing left to sweep, and nothing failed.
        $this->travel(11)->minutes();
        $this->artisan('esign:finalization:resume')->assertSuccessful();
        $this->assertCount(2, Queue::pushed(FinalizeEnvelope::class));
        $this->assertNotContains(EnvelopeEvent::FinalizationFailed->value, $scenario->signing->sink->names());
    }

    /**
     * Two dead attempts and a third still working: the live one does not count, inside the
     * resume window or past it, until the job's own timeout says no worker can still hold it.
     */
    public function test_an_attempt_still_running_is_not_counted_and_can_still_complete(): void
    {
        $scenario = FinalizationScenario::signed();
        Queue::fake([FinalizeEnvelope::class]);

        $this->attemptThatDies($scenario);
        $this->travel(11)->minutes();
        $this->attemptThatDies($scenario);
        $this->travel(11)->minutes();

        // A third worker picks it up and is busy sealing: paused after its first upload.
        $log = [];
        $slow = new Fiber(function () use ($scenario, &$log): FinalizationRun {
            $store = new RecordingArtifactStore(
                app(ArtifactStore::class),
                $log,
                static function (): void {
                    Fiber::suspend('working');
                },
                afterPut: 1,
            );

            return $scenario->finalizer(store: $store)->finalize($scenario->envelope->fresh());
        });
        $this->assertSame('working', $slow->start());

        // Inside the resume window: the sweep leaves it alone entirely.
        $this->travel(2)->minutes();
        $this->artisan('esign:finalization:resume')->assertSuccessful();
        $this->assertSame(EnvelopeState::Finalizing, $scenario->envelope->refresh()->state);
        $this->assertCount(0, Queue::pushed(FinalizeEnvelope::class));

        // A deployment with a resume window shorter than the job's timeout: past the window the
        // sweep re-dispatches, as it always has, but cannot conclude the worker is dead.
        config()->set('esign.finalization.resume_after_minutes', 1);
        $this->travel(3)->minutes();
        $this->artisan('esign:finalization:resume')->assertSuccessful();
        $this->assertSame(EnvelopeState::Finalizing, $scenario->envelope->refresh()->state);
        $this->assertCount(1, Queue::pushed(FinalizeEnvelope::class));

        // The slow worker finishes and publishes.
        $slow->resume();
        $this->assertTrue($slow->isTerminated());
        $this->assertSame(FinalizationRunState::Published, $slow->getReturn()->state);
        $this->assertSame(EnvelopeState::Completed, $scenario->envelope->refresh()->state);
        $this->assertNotContains(EnvelopeEvent::FinalizationFailed->value, $scenario->signing->sink->names());
    }

    /**
     * The sweep gives up on an attempt it has every reason to think is dead, and then that worker
     * turns out to be alive after all. The envelope lock and the publishing compare-and-swap
     * decide it: the late worker publishes nothing, and nothing is published twice.
     */
    public function test_a_late_worker_cannot_publish_after_the_sweep_has_given_up(): void
    {
        $scenario = FinalizationScenario::signed();
        Queue::fake([FinalizeEnvelope::class]);

        $this->attemptThatDies($scenario);
        $this->travel(11)->minutes();
        $this->attemptThatDies($scenario);
        $this->travel(11)->minutes();

        $log = [];
        $late = new Fiber(function () use ($scenario, &$log): FinalizationRun {
            $store = new RecordingArtifactStore(
                app(ArtifactStore::class),
                $log,
                static function (): void {
                    Fiber::suspend('stalled');
                },
                afterPut: 3,
            );

            return $scenario->finalizer(store: $store)->finalize($scenario->envelope->fresh());
        });
        $this->assertSame('stalled', $late->start());

        // Long past the job's timeout: by every measure the sweep has, the worker is gone.
        $this->travel(30)->minutes();
        $this->artisan('esign:finalization:resume')->assertSuccessful();
        $this->assertSame(EnvelopeState::FinalizationFailed, $scenario->envelope->refresh()->state);

        $late->resume();
        $this->assertTrue($late->isTerminated());

        $run = $late->getReturn();
        $this->assertSame(FinalizationRunState::Failed, $run->state);
        $this->assertStringContainsString('finalization_failed', (string) $run->error);

        $this->assertSame(EnvelopeState::FinalizationFailed, $scenario->envelope->refresh()->state);
        $this->assertSame(0, Artifact::query()->count());
        $this->assertSame(1, $this->published($scenario, EnvelopeEvent::FinalizationFailed));
        $this->assertSame(0, $this->published($scenario, EnvelopeEvent::Completed));
    }

    /**
     * An operator retry is a fresh start: the dead attempts that exhausted the bound were closed
     * out, so they do not fail the retry before it has run.
     */
    public function test_an_operator_retry_after_exhaustion_starts_a_fresh_count(): void
    {
        $scenario = FinalizationScenario::signed();
        Queue::fake([FinalizeEnvelope::class]);
        config()->set('esign.finalization.max_abandoned_attempts', 2);

        $this->attemptThatDies($scenario);
        $this->travel(11)->minutes();
        $this->artisan('esign:finalization:resume')->assertSuccessful();
        $this->attemptThatDies($scenario);
        $this->travel(11)->minutes();
        $this->artisan('esign:finalization:resume')->assertSuccessful();
        $this->assertSame(EnvelopeState::FinalizationFailed, $scenario->envelope->refresh()->state);

        // The operator gives the worker more memory and retries; the retry's job is lost.
        $scenario->machine()->retryFinalization($scenario->envelope->refresh());
        $this->travel(11)->minutes();
        $this->artisan('esign:finalization:resume')->assertSuccessful();

        $this->assertSame(EnvelopeState::Finalizing, $scenario->envelope->refresh()->state);
        $this->assertCount(2, Queue::pushed(FinalizeEnvelope::class));

        $run = $scenario->finalizer()->finalize($scenario->envelope->refresh());
        $this->assertSame(FinalizationRunState::Published, $run->state);
        $this->assertSame(EnvelopeState::Completed, $scenario->envelope->refresh()->state);
    }

    /**
     * Only attempts in a row count: one that ended with a result in between — the transient read
     * failure that deliberately leaves the envelope `finalizing` — breaks the streak.
     */
    public function test_an_attempt_that_ended_with_a_result_breaks_the_streak(): void
    {
        $scenario = FinalizationScenario::signed();
        Queue::fake([FinalizeEnvelope::class]);

        $this->attemptThatDies($scenario);
        $this->travel(1)->minutes();
        $this->attemptThatDies($scenario);
        $this->travel(1)->minutes();

        FinalizationRun::query()->create([
            'envelope_id' => $scenario->envelope->getKey(),
            'generation' => 3,
            'state' => FinalizationRunState::Failed,
            'input_snapshot' => ['snapshot_sha256' => str_repeat('0', 64)],
            'error' => 'Finalization could not read the document on the service side and will be retried.',
            'started_at' => CarbonImmutable::now(),
            'finished_at' => CarbonImmutable::now(),
        ]);

        $this->travel(11)->minutes();
        $this->artisan('esign:finalization:resume')->assertSuccessful();
        $this->attemptThatDies($scenario);

        $this->travel(11)->minutes();
        $this->artisan('esign:finalization:resume')->assertSuccessful();

        // Two dead attempts since the last one with a result: under the bound of three.
        $this->assertSame(EnvelopeState::Finalizing, $scenario->envelope->refresh()->state);
        $this->assertCount(2, Queue::pushed(FinalizeEnvelope::class));
    }

    /**
     * Start a real finalization attempt and kill it mid-render.
     *
     * The assembler suspends the Fiber the attempt runs in, and nothing ever resumes it: the
     * attempt's run row is left exactly as a worker that ran out of memory while assembling leaves
     * it, `started` and unfinished.
     */
    private function attemptThatDies(FinalizationScenario $scenario): void
    {
        $renderer = new ExecutedDocumentRenderer(new class implements PdfAssembler
        {
            public function assemble(string $pdfBytes, array $overlays = [], array $appendedDocuments = []): AssembledDocument
            {
                Fiber::suspend('killed');

                throw new \LogicException('A killed worker does not come back.');
            }
        });

        $fiber = new Fiber(static fn (): FinalizationRun => $scenario->finalizer(renderer: $renderer)
            ->finalize($scenario->envelope->fresh()));

        $this->assertSame('killed', $fiber->start());
        $this->dead[] = $fiber;
    }

    private function published(FinalizationScenario $scenario, EnvelopeEvent $event): int
    {
        return count(array_filter(
            $scenario->signing->sink->recorded,
            static fn (array $entry): bool => $entry['event'] === $event,
        ));
    }
}

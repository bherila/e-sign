<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery\Relay;

use App\Domain\Delivery\Relay\DeliveryRelay;
use App\Domain\Delivery\Webhooks\DeliveryState;
use App\Domain\Delivery\Webhooks\Jobs\DeliverWebhook;
use App\Domain\Delivery\Webhooks\Jobs\DispatchOutboxEvent;
use App\Domain\Delivery\Webhooks\Models\OutboxEvent;
use App\Domain\Delivery\Webhooks\Models\WebhookDelivery;
use App\Domain\Delivery\Webhooks\Models\WebhookEndpoint;
use App\Domain\Delivery\Webhooks\OutboxWriter;
use App\Domain\Identity\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * The durable rows are the source of truth for webhook delivery, and the relay
 * (`esign:delivery:relay`) recovers anything the queue fast path missed.
 *
 * Each test breaks one boundary the way a crash or a lost job would: the
 * dispatch after commit never reaches the queue, a fan-out dies after its first
 * endpoint, an attempt dies between recording its outcome and creating its
 * successor. Then it requires eventual delivery, nothing stranded, and exactly
 * one first attempt per (event, endpoint).
 *
 * The queue is faked throughout. "Dropping a dispatch" is replacing the fake,
 * which forgets what it was handed — exactly what a process that died before
 * its after-commit callback ran leaves behind. Jobs that are kept are run by
 * {@see drain()}, in-process, the way a worker would.
 */
class WebhookRelayTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, true> spl_object_id of every job {@see drain()} has already run. */
    private array $ran = [];

    /** @var list<int> Statuses the receiver answers with, in order; 200 once they run out. */
    private array $answers = [];

    /** Runs once, inside the next request, before the receiver answers it. */
    private ?\Closure $duringRequest = null;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Http::fake(function () {
            if ($this->duringRequest !== null) {
                $hook = $this->duringRequest;
                $this->duringRequest = null;
                $hook();
            }

            $status = array_shift($this->answers) ?? 200;

            return Http::response($status === 200 ? '{"ok":true}' : '', $status);
        });
    }

    public function test_an_event_whose_fan_out_job_never_reached_the_queue_is_fanned_out_by_the_relay(): void
    {
        $workspace = Workspace::factory()->create();
        $endpoint = WebhookEndpoint::factory()->for($workspace)->create();

        $event = $this->record($workspace);

        // The process died after the commit and before the after-commit dispatch.
        $this->dropQueuedJobs();

        $this->assertSame(0, WebhookDelivery::query()->count());

        // Inside the lease the fast path is still presumed to be on its way.
        $this->relay();
        $this->assertSame(0, WebhookDelivery::query()->count());

        $this->travel(10)->minutes();
        $this->relay();
        $this->drain();

        $this->assertDeliveredOnce($event, $endpoint);
        $this->assertNothingStranded();

        // And it is done: a second pass finds nothing.
        $this->relay();
        $this->drain();
        $this->assertDeliveredOnce($event, $endpoint);
        Http::assertSentCount(1);
    }

    public function test_a_pending_delivery_whose_job_was_lost_is_dispatched_again(): void
    {
        $workspace = Workspace::factory()->create();
        $endpoint = WebhookEndpoint::factory()->for($workspace)->create();

        $event = $this->record($workspace);
        $this->drain(DispatchOutboxEvent::class);

        // The delivery row exists; its job was lost.
        $this->assertSame(1, WebhookDelivery::query()->count());
        $this->dropQueuedJobs();

        $this->relay();
        Queue::assertNotPushed(DeliverWebhook::class);

        $this->travel(10)->minutes();
        $this->relay();
        $this->drain();

        $this->assertDeliveredOnce($event, $endpoint);
        $this->assertNothingStranded();
    }

    public function test_a_fan_out_that_died_after_its_first_endpoint_can_be_retried_to_completion(): void
    {
        $workspace = Workspace::factory()->create();
        $first = WebhookEndpoint::factory()->for($workspace)->create();
        $second = WebhookEndpoint::factory()->for($workspace)->create();

        $event = $this->record($workspace);
        [$fanOut] = $this->takeQueued(DispatchOutboxEvent::class);

        // Crash once the first endpoint's attempt has been written.
        $this->failAfterQuery(
            fn (QueryExecuted $query): bool => str_starts_with(strtolower($query->sql), 'insert')
                && str_contains($query->sql, 'webhook_deliveries'),
        );

        try {
            $this->app->call([$fanOut, 'handle']);
            $this->fail('The injected crash should have interrupted the fan-out.');
        } catch (RuntimeException $crash) {
            $this->assertSame('injected crash', $crash->getMessage());
        }

        // The queue retries the job. It must reach the second endpoint rather than
        // colliding with the first one's attempt.
        $this->app->call([$fanOut, 'handle']);
        $this->drain();

        $this->assertDeliveredOnce($event, $first);
        $this->assertDeliveredOnce($event, $second);
        $this->assertNothingStranded();
    }

    public function test_a_partial_fan_out_left_behind_is_completed_by_the_relay_without_duplicates(): void
    {
        $workspace = Workspace::factory()->create();
        $first = WebhookEndpoint::factory()->for($workspace)->create();
        $second = WebhookEndpoint::factory()->for($workspace)->create();

        $event = $this->record($workspace);
        $this->dropQueuedJobs();

        // What a fan-out that died between endpoints leaves: the first endpoint's
        // attempt, pending, with no job, and nothing for the second.
        WebhookDelivery::create([
            'outbox_event_id' => $event->getKey(),
            'webhook_endpoint_id' => $first->getKey(),
            'attempt' => 1,
            'state' => DeliveryState::Pending,
            'next_attempt_at' => CarbonImmutable::now(),
        ]);

        $this->travel(10)->minutes();
        $this->relay();
        $this->drain();

        $this->assertDeliveredOnce($event, $first);
        $this->assertDeliveredOnce($event, $second);
        $this->assertNothingStranded();
    }

    public function test_a_crash_between_settling_an_attempt_and_creating_its_retry_strands_nothing(): void
    {
        $this->answers = [503];

        $workspace = Workspace::factory()->create();
        $endpoint = WebhookEndpoint::factory()->for($workspace)->create();

        $event = $this->record($workspace);
        $this->drain(DispatchOutboxEvent::class);
        [$attempt] = $this->takeQueued(DeliverWebhook::class);

        // Crash immediately after the attempt is recorded as failed, before its
        // successor exists.
        $this->failAfterQuery(
            fn (QueryExecuted $query): bool => str_starts_with(strtolower($query->sql), 'update')
                && str_contains($query->sql, 'webhook_deliveries')
                && in_array(DeliveryState::Failed->value, $query->bindings, true),
        );

        try {
            $this->app->call([$attempt, 'handle']);
            $this->fail('The injected crash should have interrupted the attempt.');
        } catch (RuntimeException $crash) {
            $this->assertSame('injected crash', $crash->getMessage());
        }

        // Settling and scheduling the successor are one fact: either the attempt is
        // still open, or its retry exists. Never a failure that promises a retry
        // nobody will make.
        $this->assertNothingStranded(allowPendingWithoutJob: true);

        $this->travel(10)->minutes();
        $this->relay();
        $this->drain();

        $this->assertDeliveredOnce($event, $endpoint);
        $this->assertNothingStranded();
    }

    public function test_a_stalled_worker_that_fails_after_being_replaced_leaves_the_replacements_outcome(): void
    {
        $workspace = Workspace::factory()->create();
        $endpoint = WebhookEndpoint::factory()->for($workspace)->create();

        $event = $this->record($workspace);
        $this->drain(DispatchOutboxEvent::class);
        [$stalled] = $this->takeQueued(DeliverWebhook::class);

        // Worker A sends and stalls past its lease before the answer arrives. Meanwhile the
        // relay dispatches worker B, which delivers (200). Then A's answer comes back: 503.
        $this->answers = [200, 503];
        $this->duringRequest = function (): void {
            $this->travel(10)->minutes();
            $this->relay();
            $this->drain(DeliverWebhook::class);
        };

        $this->app->call([$stalled, 'handle']);

        $delivery = WebhookDelivery::query()->sole();
        $this->assertSame(DeliveryState::Succeeded, $delivery->state);
        $this->assertSame(200, $delivery->response_status);
        $this->assertSame(0, $endpoint->refresh()->consecutive_failures);
        Http::assertSentCount(2);
        $this->assertNothingStranded();
    }

    public function test_a_failed_attempt_whose_retry_was_never_created_is_retried_by_the_relay(): void
    {
        $workspace = Workspace::factory()->create();
        $endpoint = WebhookEndpoint::factory()->for($workspace)->create();

        $event = $this->record($workspace);
        $this->drain(DispatchOutboxEvent::class);
        $this->dropQueuedJobs();

        // An attempt that an earlier release settled as "failed, retry due" and then
        // died before writing the retry.
        WebhookDelivery::query()->update([
            'state' => DeliveryState::Failed->value,
            'attempted_at' => CarbonImmutable::now(),
            'response_status' => 503,
            'error' => 'The endpoint answered HTTP 503.',
            'next_attempt_at' => CarbonImmutable::now()->addMinute(),
        ]);

        $this->travel(10)->minutes();
        $this->relay();
        $this->drain();

        $retry = WebhookDelivery::query()->where('attempt', 2)->sole();
        $this->assertSame(DeliveryState::Succeeded, $retry->state);
        $this->assertSame($endpoint->getKey(), $retry->webhook_endpoint_id);
        $this->assertSame($event->getKey(), $retry->outbox_event_id);
        $this->assertNothingStranded();

        // The receiver's deduplication key is the event, not the attempt.
        $request = $this->onlyRequest();
        $this->assertSame($event->public_id, $request->header('X-Esign-Event-Id')[0]);
        $this->assertSame($event->public_id, json_decode($request->body(), true)['id']);
        $this->assertSame('2', $request->header('X-Esign-Attempt')[0]);
    }

    public function test_an_event_recovered_late_goes_only_to_endpoints_that_existed_when_it_was_recorded(): void
    {
        $workspace = Workspace::factory()->create();
        $existing = WebhookEndpoint::factory()->for($workspace)->create();

        $event = $this->record($workspace);
        $this->dropQueuedJobs();

        $this->travel(10)->minutes();
        $later = WebhookEndpoint::factory()->for($workspace)->create();

        $this->relay();
        $this->drain();

        $this->assertDeliveredOnce($event, $existing);
        $this->assertSame(0, WebhookDelivery::query()->where('webhook_endpoint_id', $later->getKey())->count());
    }

    public function test_two_relays_running_at_once_claim_disjoint_deliveries(): void
    {
        $workspace = Workspace::factory()->create();
        WebhookEndpoint::factory()->for($workspace)->count(4)->create();

        $this->record($workspace);
        $this->drain(DispatchOutboxEvent::class);
        $this->dropQueuedJobs();
        $this->travel(10)->minutes();

        $a = $this->app->make(DeliveryRelay::class);
        $b = $this->app->make(DeliveryRelay::class);
        $now = CarbonImmutable::now();

        // Both read the same candidates before either claims anything.
        $seenByA = $a->strandedDeliveryIds($now);
        $seenByB = $b->strandedDeliveryIds($now);
        $this->assertCount(4, $seenByA);
        $this->assertSame($seenByA, $seenByB);

        // A gets to the first two first; B tries all four; A then tries the rest.
        $claimedByA = array_values(array_filter(array_slice($seenByA, 0, 2), fn (int $id): bool => $a->claimDelivery($id, $now)));
        $claimedByB = array_values(array_filter($seenByB, fn (int $id): bool => $b->claimDelivery($id, $now)));
        $claimedByA = [...$claimedByA, ...array_values(array_filter(array_slice($seenByA, 2), fn (int $id): bool => $a->claimDelivery($id, $now)))];

        $this->assertSame([], array_intersect($claimedByA, $claimedByB));
        $this->assertEqualsCanonicalizing($seenByA, [...$claimedByA, ...$claimedByB]);

        // And once claimed, a row is nobody's candidate until its lease runs out.
        $this->assertSame([], $a->strandedDeliveryIds($now));
    }

    public function test_two_relays_fanning_out_the_same_event_create_each_delivery_once(): void
    {
        $workspace = Workspace::factory()->create();
        $endpoint = WebhookEndpoint::factory()->for($workspace)->create();

        $event = $this->record($workspace);
        [$fastPath] = $this->takeQueued(DispatchOutboxEvent::class);

        $this->travel(10)->minutes();

        // The relay and a late fast-path job reach the same event.
        $this->relay();
        $this->app->call([$fastPath, 'handle']);
        $this->relay();
        $this->drain();

        $this->assertDeliveredOnce($event, $endpoint);
        Http::assertSentCount(1);
    }

    public function test_the_relay_is_a_no_op_when_there_is_nothing_to_do(): void
    {
        $workspace = Workspace::factory()->create();
        WebhookEndpoint::factory()->for($workspace)->create();

        $this->record($workspace);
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

    public function test_the_relay_sends_nothing_from_a_restored_copy(): void
    {
        $workspace = Workspace::factory()->create();
        WebhookEndpoint::factory()->for($workspace)->create();

        $this->record($workspace);
        $this->dropQueuedJobs();
        $this->travel(10)->minutes();

        config()->set('esign.restore_drill', true);

        $this->artisan('esign:delivery:relay')->assertSuccessful();

        $this->assertSame(0, WebhookDelivery::query()->count());
        Queue::assertNothingPushed();
    }

    private function record(Workspace $workspace): OutboxEvent
    {
        return DB::transaction(fn (): OutboxEvent => $this->app->make(OutboxWriter::class)->record(
            $workspace,
            'signing_request.sent',
            ['signing_request' => ['id' => 'sr_relay']],
        ));
    }

    private function relay(): void
    {
        $this->artisan('esign:delivery:relay')->assertSuccessful();
    }

    /**
     * The fake forgets every job it was handed, as a queue that never received
     * them would.
     */
    private function dropQueuedJobs(): void
    {
        Queue::fake();
        $this->ran = [];
    }

    /**
     * Take the queued jobs of one class without running them.
     *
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
     * Run queued jobs the way a worker would, including any they queue in turn.
     *
     * @param  class-string|null  $only
     */
    private function drain(?string $only = null): void
    {
        do {
            $ran = 0;

            foreach ($only === null ? [DispatchOutboxEvent::class, DeliverWebhook::class] : [$only] as $class) {
                foreach ($this->takeQueued($class) as $job) {
                    $this->app->call([$job, 'handle']);
                    $ran++;
                }
            }
        } while ($ran > 0);
    }

    /**
     * Throw once, immediately after the first query that matches, so the work
     * that query did is kept unless something rolls it back.
     *
     * @param  callable(QueryExecuted): bool  $matches
     */
    private function failAfterQuery(callable $matches): void
    {
        $armed = true;

        DB::listen(function (QueryExecuted $query) use (&$armed, $matches): void {
            if ($armed && $matches($query)) {
                $armed = false;

                throw new RuntimeException('injected crash');
            }
        });
    }

    private function assertDeliveredOnce(OutboxEvent $event, WebhookEndpoint $endpoint): void
    {
        $attempts = WebhookDelivery::query()
            ->where('outbox_event_id', $event->getKey())
            ->where('webhook_endpoint_id', $endpoint->getKey())
            ->orderBy('attempt')
            ->get();

        $this->assertSame(1, $attempts->where('attempt', 1)->count(), 'Exactly one first attempt per (event, endpoint).');
        $this->assertSame(1, $attempts->where('state', DeliveryState::Succeeded)->count(), 'Delivered exactly once.');
    }

    /**
     * Nothing waits on a job that does not exist, and no failure promises a retry
     * that was never written.
     */
    private function assertNothingStranded(bool $allowPendingWithoutJob = false): void
    {
        $orphanedRetries = WebhookDelivery::query()
            ->where('state', DeliveryState::Failed->value)
            ->whereNotNull('next_attempt_at')
            ->get()
            ->filter(fn (WebhookDelivery $failed): bool => ! WebhookDelivery::query()
                ->where('outbox_event_id', $failed->outbox_event_id)
                ->where('webhook_endpoint_id', $failed->webhook_endpoint_id)
                ->where('attempt', $failed->attempt + 1)
                ->exists());

        $this->assertCount(0, $orphanedRetries, 'A failed attempt promised a retry that does not exist.');

        if (! $allowPendingWithoutJob) {
            $this->assertSame(0, WebhookDelivery::query()->where('state', DeliveryState::Pending->value)->count());
        }

        $this->assertSame(0, DB::table('outbox_events')->whereNull('fanned_out_at')->count());
    }

    private function onlyRequest(): Request
    {
        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);

        return $recorded[0][0];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshotRows(): array
    {
        return [
            'outbox_events' => DB::table('outbox_events')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
            'webhook_deliveries' => DB::table('webhook_deliveries')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
        ];
    }
}

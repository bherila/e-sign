<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery\Relay;

use App\Domain\Delivery\Relay\DeliveryRelay;
use App\Domain\Delivery\Webhooks\DeliveryState;
use App\Domain\Delivery\Webhooks\Models\OutboxEvent;
use App\Domain\Delivery\Webhooks\Models\WebhookDelivery;
use App\Domain\Delivery\Webhooks\Models\WebhookEndpoint;
use App\Domain\Identity\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The backfill in the migration that adds `outbox_events.fanned_out_at`.
 *
 * Events from before the column existed are stamped when their fan-out is known to be over,
 * and left for the relay when it may never have happened. Running it again changes nothing.
 */
class RelayColumnsBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_settled_events_are_stamped_and_possibly_lost_ones_are_left_for_the_relay(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-08 12:00:00'));

        // A workspace with an endpoint, created before every event below.
        $subscribed = Workspace::factory()->create();
        $endpoint = WebhookEndpoint::factory()->for($subscribed)->create();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-08 12:05:00'));

        $delivered = $this->event($subscribed);
        WebhookDelivery::create([
            'outbox_event_id' => $delivered->getKey(),
            'webhook_endpoint_id' => $endpoint->getKey(),
            'attempt' => 1,
            'state' => DeliveryState::Succeeded,
            'next_attempt_at' => CarbonImmutable::now(),
        ]);

        // Had endpoints, has no attempt: a filter that wanted nothing, or a lost fan-out.
        $possiblyLost = $this->event($subscribed);

        // Nobody to fan out to when it was recorded.
        $unsubscribed = $this->event(Workspace::factory()->create());

        DB::table('outbox_events')->update(['fanned_out_at' => null]);

        $this->backfill();

        $this->assertSame('2026-09-08 12:05:00', $this->stamp($delivered));
        $this->assertSame('2026-09-08 12:05:00', $this->stamp($unsubscribed));
        $this->assertNull($this->stamp($possiblyLost));

        // Idempotent: a second run touches nothing it already stamped and still leaves the
        // undecided event to the relay.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-09 08:00:00'));
        $this->backfill();

        $this->assertSame('2026-09-08 12:05:00', $this->stamp($delivered));
        $this->assertNull($this->stamp($possiblyLost));
    }

    public function test_a_fan_out_the_previous_release_left_part_way_is_left_for_the_relay(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-08 12:00:00'));
        $workspace = Workspace::factory()->create();
        $first = WebhookEndpoint::factory()->for($workspace)->create();
        $second = WebhookEndpoint::factory()->for($workspace)->create();
        // Neither of these was owed the event: one filters it out, one is disabled.
        WebhookEndpoint::factory()->for($workspace)->create(['event_filter' => ['envelope.completed']]);
        WebhookEndpoint::factory()->for($workspace)->create(['disabled_at' => CarbonImmutable::now()]);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-08 12:05:00'));

        // The previous release committed each endpoint's attempt on its own and stopped
        // after the first.
        $partial = $this->event($workspace);
        $this->firstAttempt($partial, $first);

        // Every endpoint that wanted it has its attempt.
        $complete = $this->event($workspace);
        $this->firstAttempt($complete, $first);
        $this->firstAttempt($complete, $second);

        DB::table('outbox_events')->update(['fanned_out_at' => null]);

        $this->backfill();

        $this->assertNull($this->stamp($partial));
        $this->assertSame('2026-09-08 12:05:00', $this->stamp($complete));

        // The relay's fan-out fills in the missing endpoint only.
        Queue::fake();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-08 13:00:00'));
        app(DeliveryRelay::class)->run();

        $this->assertNotNull($this->stamp($partial));
        $this->assertSame(1, WebhookDelivery::query()->where('outbox_event_id', $partial->getKey())->where('webhook_endpoint_id', $first->getKey())->count());
        $this->assertSame(1, WebhookDelivery::query()->where('outbox_event_id', $partial->getKey())->where('webhook_endpoint_id', $second->getKey())->count());
        $this->assertSame(2, WebhookDelivery::query()->where('outbox_event_id', $partial->getKey())->count());
    }

    public function test_an_event_no_endpoint_wanted_is_settled(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-08 12:00:00'));
        $workspace = Workspace::factory()->create();
        WebhookEndpoint::factory()->for($workspace)->create(['event_filter' => ['envelope.completed']]);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-08 12:05:00'));
        $unwanted = $this->event($workspace);
        DB::table('outbox_events')->update(['fanned_out_at' => null]);

        $this->backfill();

        $this->assertSame('2026-09-08 12:05:00', $this->stamp($unwanted));
    }

    public function test_an_event_recorded_after_the_endpoint_snapshot_is_left_for_the_relay(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-08 12:00:00'));
        $workspace = Workspace::factory()->create();
        DB::table('outbox_events')->update(['fanned_out_at' => null]);

        // The previous release is still taking writes: right after the backfill reads the
        // endpoints, someone registers one and an event it wants is recorded.
        $late = null;
        DB::listen(function ($query) use ($workspace, &$late): void {
            if ($late !== null || ! str_contains($query->sql, 'webhook_endpoints')) {
                return;
            }
            $late = false;
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-08 12:01:00'));
            WebhookEndpoint::factory()->for($workspace)->create();
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-08 12:02:00'));
            $late = $this->event($workspace);
        });

        $this->backfill();

        $this->assertInstanceOf(OutboxEvent::class, $late);
        $this->assertNull($this->stamp($late));
    }

    private function firstAttempt(OutboxEvent $event, WebhookEndpoint $endpoint): void
    {
        WebhookDelivery::create([
            'outbox_event_id' => $event->getKey(),
            'webhook_endpoint_id' => $endpoint->getKey(),
            'attempt' => 1,
            'state' => DeliveryState::Succeeded,
            'next_attempt_at' => CarbonImmutable::now(),
        ]);
    }

    private function backfill(): void
    {
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_17_000001_add_delivery_relay_columns.php');

        (fn () => $this->backfillSettledEvents())->call($migration);
    }

    private function event(Workspace $workspace): OutboxEvent
    {
        $event = new OutboxEvent([
            'workspace_id' => $workspace->getKey(),
            'event_name' => 'signing_request.sent',
            'payload' => [],
            'canonical_body' => '{}',
            'occurred_at' => CarbonImmutable::now(),
        ]);
        $event->public_id = (string) Str::ulid();
        $event->save();

        return $event;
    }

    private function stamp(OutboxEvent $event): ?string
    {
        $value = DB::table('outbox_events')->where('id', $event->getKey())->value('fanned_out_at');

        return $value === null ? null : CarbonImmutable::parse((string) $value)->format('Y-m-d H:i:s');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }
}

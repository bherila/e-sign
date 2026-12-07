<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery\Relay;

use App\Domain\Delivery\Webhooks\DeliveryState;
use App\Domain\Delivery\Webhooks\Models\OutboxEvent;
use App\Domain\Delivery\Webhooks\Models\WebhookDelivery;
use App\Domain\Delivery\Webhooks\Models\WebhookEndpoint;
use App\Domain\Identity\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    private function backfill(): void
    {
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_16_000001_add_delivery_relay_columns.php');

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

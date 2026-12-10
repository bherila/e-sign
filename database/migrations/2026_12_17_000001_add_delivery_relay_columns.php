<?php

declare(strict_types=1);

use App\Domain\Delivery\Webhooks\Models\WebhookEndpoint;
use App\Domain\Delivery\Webhooks\WebhookDispatcher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The bookkeeping the delivery relay (`esign:delivery:relay`) reads, so the durable rows are
 * the source of truth for what still has to go out, and a lost queue job is recovered rather
 * than lost with it (docs/delivery/webhooks.md, "Durability").
 *
 * Additive only, and safe while the previous release is still running:
 *
 * - **`outbox_events.fanned_out_at`.** Null until the event's first attempts exist for every
 *   endpoint that wants it. The previous release writes events without it; the relay fans
 *   those out again, which creates nothing, because fan-out is idempotent per (event,
 *   endpoint), and then stamps them. The backfill below stamps the events that are already
 *   settled, and is idempotent: it only touches rows that are still null.
 * - **`lease_expires_at` and `claimed_at`** on `webhook_deliveries` and `outbound_mails`. Null
 *   on every existing row and on every row the previous release writes; the relay then falls
 *   back to the row's due time, so a row the old code queued is left alone for one lease
 *   before it is considered stranded.
 * - **`envelope_mail_intents`**, a new table: one row per committed envelope event that owes
 *   mail, written in the transition's transaction. The previous release writes none and
 *   dispatches its scheduling job exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_events', function (Blueprint $table): void {
            // Bookkeeping, not part of the event: the event's identity and bytes stay
            // immutable. Written only through the query builder by the dispatcher.
            $table->timestamp('fanned_out_at')->nullable();
            $table->index(['fanned_out_at', 'created_at']);
        });

        Schema::table('webhook_deliveries', function (Blueprint $table): void {
            // Until when the job last handed to the queue for this row is presumed alive.
            $table->timestamp('lease_expires_at')->nullable();
            // When a worker last started this attempt; the claim that stops two copies of
            // the job posting at once.
            $table->timestamp('claimed_at')->nullable();
        });

        Schema::table('outbound_mails', function (Blueprint $table): void {
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
        });

        Schema::create('envelope_mail_intents', function (Blueprint $table): void {
            $table->id();
            // One intent per event. RESTRICT: events are never deleted, and the intent is
            // the reason the event's mail exists.
            $table->foreignId('outbox_event_id')->unique()->constrained('outbox_events')->restrictOnDelete();
            // The envelope's public ULID, as the scheduling job carries it. Not a foreign key:
            // the job already treats a missing envelope as nothing to say.
            $table->string('envelope_public_id', 26);
            $table->string('event_name', 128);
            // Set in the same transaction that writes the messages, so either all of an
            // event's messages exist and this is set, or neither.
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['scheduled_at', 'created_at']);
        });

        $this->backfillSettledEvents();
    }

    public function down(): void
    {
        Schema::dropIfExists('envelope_mail_intents');

        Schema::table('outbound_mails', function (Blueprint $table): void {
            $table->dropColumn(['lease_expires_at', 'claimed_at']);
        });

        Schema::table('webhook_deliveries', function (Blueprint $table): void {
            $table->dropColumn(['lease_expires_at', 'claimed_at']);
        });

        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->dropIndex(['fanned_out_at', 'created_at']);
            $table->dropColumn('fanned_out_at');
        });
    }

    /**
     * Stamp every existing event whose fan-out is known to be over: every endpoint that fan-out
     * would choose for it has its first attempt. That is the endpoints of its workspace that
     * existed when it was recorded, are enabled, and want its name — the same selection
     * {@see WebhookDispatcher::fanOutIfPending()} makes. An event
     * none of them wants (or whose workspace had none) is settled with nothing to send.
     *
     * One attempt is not enough: the previous release committed each endpoint's attempt on its
     * own, so a fan-out that stopped between endpoints left some with an attempt and some
     * without. Such an event is left unstamped, and the relay fills in only the missing ones —
     * an attempt that exists is never written or dispatched again. So is an event that had an
     * endpoint wanting it and no attempt at all, whose after-commit dispatch was lost.
     *
     * In id-ordered chunks so a large table is not one long-running statement, and only ever on
     * rows still null, so running it again changes nothing.
     */
    private function backfillSettledEvents(): void
    {
        // The previous release may still be writing. An event recorded after this bound may
        // have an endpoint registered after the snapshot below; it is left for the relay,
        // which reads the endpoints as they are when it fans out.
        $bound = (int) DB::table('outbox_events')->max('id');

        $endpoints = DB::table('webhook_endpoints')
            ->whereNull('disabled_at')
            ->get(['id', 'workspace_id', 'created_at', 'event_filter'])
            ->groupBy('workspace_id');

        DB::table('outbox_events')
            ->whereNull('fanned_out_at')
            ->where('id', '<=', $bound)
            ->select(['id', 'workspace_id', 'event_name', 'created_at'])
            ->chunkById(1000, function ($events) use ($endpoints): void {
                $attempted = DB::table('webhook_deliveries')
                    ->whereIn('outbox_event_id', $events->pluck('id'))
                    ->distinct()
                    ->get(['outbox_event_id', 'webhook_endpoint_id'])
                    ->groupBy('outbox_event_id')
                    ->map(fn ($rows): array => $rows->pluck('webhook_endpoint_id')->map(fn ($id): int => (int) $id)->all());

                $settled = [];

                foreach ($events as $event) {
                    $owed = collect($endpoints->get($event->workspace_id, []))
                        ->filter(fn (object $endpoint): bool => $event->created_at === null
                            || $endpoint->created_at === null
                            || strtotime((string) $endpoint->created_at) <= strtotime((string) $event->created_at))
                        ->filter(fn (object $endpoint): bool => self::wants($endpoint->event_filter, (string) $event->event_name))
                        ->map(fn (object $endpoint): int => (int) $endpoint->id);

                    if ($owed->diff($attempted->get($event->id, []))->isEmpty()) {
                        $settled[] = (int) $event->id;
                    }
                }

                if ($settled !== []) {
                    DB::table('outbox_events')
                        ->whereIn('id', $settled)
                        ->whereNull('fanned_out_at')
                        ->update(['fanned_out_at' => DB::raw('COALESCE(created_at, occurred_at)')]);
                }
            });
    }

    /** As {@see WebhookEndpoint::wants()}, on the stored column. */
    private static function wants(mixed $filter, string $eventName): bool
    {
        $names = is_string($filter) ? json_decode($filter, true) : $filter;

        return ! is_array($names) || $names === [] || in_array($eventName, $names, true);
    }
};

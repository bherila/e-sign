<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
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
     * Stamp every existing event whose fan-out is known to be over: it has at least one
     * attempt, or its workspace had no endpoint when it was recorded, so there was nobody to
     * fan out to.
     *
     * What is left unstamped is an event that had endpoints and has no attempt at all: either
     * no endpoint's filter wanted it, which the relay settles by creating nothing, or the
     * after-commit dispatch that should have fanned it out was lost — the defect this column
     * exists to close. The relay delivers those, late, to the endpoints that existed when the
     * event was recorded.
     *
     * In id ranges so a large table is not one long-running UPDATE, and only ever on rows
     * still null, so running it again changes nothing.
     */
    private function backfillSettledEvents(): void
    {
        $max = (int) DB::table('outbox_events')->max('id');

        for ($from = 1; $from <= $max; $from += 1000) {
            DB::table('outbox_events')
                ->whereBetween('id', [$from, $from + 999])
                ->whereNull('fanned_out_at')
                ->where(function (Builder $query): void {
                    $query
                        ->whereExists(fn (Builder $deliveries) => $deliveries
                            ->selectRaw('1')
                            ->from('webhook_deliveries')
                            ->whereColumn('webhook_deliveries.outbox_event_id', 'outbox_events.id'))
                        ->orWhereNotExists(fn (Builder $endpoints) => $endpoints
                            ->selectRaw('1')
                            ->from('webhook_endpoints')
                            ->whereColumn('webhook_endpoints.workspace_id', 'outbox_events.workspace_id')
                            ->whereColumn('webhook_endpoints.created_at', '<=', 'outbox_events.created_at'));
                })
                ->update(['fanned_out_at' => DB::raw('COALESCE(created_at, occurred_at)')]);
        }
    }
};

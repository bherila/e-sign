<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contract terms, the status derived from them, and the webhooks that derivation has emitted
 * (docs/contracts/README.md).
 *
 * ## `contract_terms`
 *
 * Append-only. One row is one field set on one instrument, by one actor, at one time. Nothing
 * updates or deletes a row: a correction is a later row for the same instrument and field, and
 * the latest row (highest `id`) wins. `value` is the field's canonical text — `Y-m-d` for the
 * dates, `1`/`0` for `auto_renew`, a decimal integer for the counts — and NULL is a value
 * ("no fixed end", "no notice period"), distinct from the field never having been set on that
 * instrument, which is the absence of a row. `change_id` groups the rows one request wrote, so
 * the history reads as changes rather than single fields; `note` is the reason given for it.
 *
 * ## New columns on `contracts`
 *
 * What the status calculator derived the last time it ran, kept so the list can filter on it:
 * the effective date, the end of the current term (rolled forward past any renewals), the
 * notice deadline of a term that will renew, the effective date of a recorded termination, and
 * the day the contract will stop if nothing else is recorded (`ends_on`: a term end that will not
 * renew, or the termination, whichever is first; null while it runs open-ended).
 * All `date` columns holding `Y-m-d`, compared as dates on every engine. Nullable, so the
 * contracts that exist before this migration read as having no terms, which is what they have.
 *
 * ## `contract_notifications`
 *
 * One row per webhook the status refresh emitted, unique on (contract, event, period) where the
 * period names the term end or termination the event is about. The unique index is what makes
 * "exactly once" hold when two refreshes race: the loser's insert fails and its transaction —
 * outbox row included — rolls back.
 *
 * RESTRICT foreign keys and `dateTime` columns, as in the contracts migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_terms', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('contract_id')->constrained('contracts')->restrictOnDelete();
            $table->foreignId('instrument_id')->constrained('contract_instruments')->restrictOnDelete();
            $table->ulid('change_id');
            $table->string('field', 32);
            $table->string('value', 32)->nullable();
            $table->string('note', 1000)->nullable();
            $table->string('set_by_type', 32);
            $table->string('set_by_id', 191)->nullable();
            $table->string('set_by_label', 191)->nullable();
            $table->dateTime('set_at');
            $table->dateTime('created_at')->nullable();

            $table->index(['contract_id', 'id']);
            $table->index(['instrument_id', 'field']);
            $table->index('change_id');
        });

        Schema::table('contracts', function (Blueprint $table): void {
            $table->date('effective_date')->nullable();
            $table->date('current_term_end')->nullable();
            $table->date('notice_deadline')->nullable();
            $table->date('terminates_on')->nullable();
            $table->date('ends_on')->nullable();

            $table->index(['workspace_id', 'current_term_end']);
            $table->index(['workspace_id', 'notice_deadline']);
            $table->index(['workspace_id', 'ends_on']);
        });

        Schema::create('contract_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contract_id')->constrained('contracts')->restrictOnDelete();
            $table->string('event', 64);
            $table->string('period', 64);
            $table->ulid('outbox_event_id')->nullable();
            $table->dateTime('emitted_at');

            $table->unique(['contract_id', 'event', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_notifications');

        Schema::table('contracts', function (Blueprint $table): void {
            $table->dropIndex(['workspace_id', 'current_term_end']);
            $table->dropIndex(['workspace_id', 'notice_deadline']);
            $table->dropIndex(['workspace_id', 'ends_on']);
            $table->dropColumn(['effective_date', 'current_term_end', 'notice_deadline', 'terminates_on', 'ends_on']);
        });

        Schema::dropIfExists('contract_terms');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Amendments, renewals and terminations (docs/contracts/README.md, "Changing a contract").
 *
 * ## `contract_envelope_links`
 *
 * An envelope sent against an existing contract: which contract, as what kind of instrument, and
 * who said so. Owned by the Contracts module; Signing and Preparation never read it, so an
 * envelope carries no trace of contracts. The recorder reads it when the envelope completes and
 * attaches the envelope there instead of starting a new contract.
 *
 * - `envelope_id` is unique (one envelope, one link) and **cascades**: retention hard-deletes an
 *   abandoned draft through the query builder without knowing this table exists, and the link
 *   of a draft that never went anywhere goes with it.
 * - `contract_id` restricts, like every other reference to a contract: a contract is never
 *   deleted.
 * - Mutable while the envelope is a draft (set, changed, cleared; each audited), and read once at
 *   completion. It is an intention, not history: the history is the instrument it becomes.
 *
 * ## `contract_instrument_moves`
 *
 * An instrument moved from one contract to another. Append-only (the model throws on update and
 * delete): a move is an audited event, not an edit, and this table is how the earlier link stays
 * visible after the instrument row itself names its new contract. Each row keeps the sequence
 * the instrument had before and the one it was given after.
 *
 * ## `contract_instruments.note`
 *
 * Free text about one instrument: the reason given for a recorded notice, or why an envelope sent
 * against a contract had to start a contract of its own.
 *
 * RESTRICT foreign keys (but the one above) and `dateTime` columns, as in the other contracts
 * migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_envelope_links', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->foreignId('envelope_id')->unique()->constrained('envelopes')->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained('contracts')->restrictOnDelete();
            $table->string('kind', 32);
            $table->boolean('restates')->default(false);
            $table->date('effective_date')->nullable();
            $table->string('linked_by_type', 32);
            $table->string('linked_by_id', 191)->nullable();
            $table->string('linked_by_label', 191)->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->index('contract_id');
        });

        Schema::create('contract_instrument_moves', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('instrument_id')->constrained('contract_instruments')->restrictOnDelete();
            $table->foreignId('from_contract_id')->constrained('contracts')->restrictOnDelete();
            $table->foreignId('to_contract_id')->constrained('contracts')->restrictOnDelete();
            $table->unsignedInteger('from_sequence');
            $table->unsignedInteger('to_sequence');
            $table->string('reason', 1000);
            $table->string('moved_by_type', 32);
            $table->string('moved_by_id', 191)->nullable();
            $table->string('moved_by_label', 191)->nullable();
            $table->dateTime('moved_at');
            $table->dateTime('created_at')->nullable();

            $table->index(['instrument_id', 'id']);
            $table->index('from_contract_id');
            $table->index('to_contract_id');
        });

        Schema::table('contract_instruments', function (Blueprint $table): void {
            $table->string('note', 1000)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contract_instruments', function (Blueprint $table): void {
            $table->dropColumn('note');
        });

        Schema::dropIfExists('contract_instrument_moves');
        Schema::dropIfExists('contract_envelope_links');
    }
};

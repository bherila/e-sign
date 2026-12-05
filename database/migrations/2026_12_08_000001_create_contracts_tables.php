<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contracts and their instruments (docs/contracts/README.md).
 *
 * A **contract** is the ongoing relationship an executed agreement starts; an **instrument** is
 * one executed document in its history. Signing is untouched: an envelope still ends at
 * `completed`, and a contract refers to it from the outside, never the other way round.
 *
 * ## `contracts`
 *
 * - `counterparties` is a JSON list of `{name, email}` copied as plain text. These are not
 *   recipients and nothing signs from them; an imported agreement has counterparties and no
 *   recipient rows at all.
 * - `counterparty_search` is the counterparties flattened to lower-case text, written by the
 *   model whenever `counterparties` changes, so the counterparty filter is one portable `LIKE`.
 *   Searching the JSON itself would be case-sensitive on MySQL (its JSON type compares under a
 *   binary collation) and would miss accented names, which the array cast stores escaped.
 * - `reference` is chosen by the workspace and unique within it when set. Nullable, and both
 *   engines and SQLite allow any number of NULLs under a unique index, so the constraint only
 *   ever bites on two equal references.
 * - `status` is a short string rather than a database enum, so the statuses terms will derive
 *   (`pending`, `expiring`, `expired`, `terminated`, `superseded`) arrive without a migration.
 *   Every contract this release can know about is `active`.
 * - `flags` is a JSON object keyed by flag name (`original_not_on_file`,
 *   `history_needs_review`), each with the reason it was raised. Empty until import exists.
 * - `ended_at` is when the relationship ended (expiry or termination). Nothing sets it yet;
 *   retention reads it now so that the day terms set it, the executed-document window starts
 *   counting from it without a second change to retention.
 * - `legal_hold_*` mirror the three envelope columns: the fact, the reason, a free-text actor
 *   label. A hold here protects every instrument's envelope.
 *
 * ## `contract_instruments`
 *
 * - `source` is `envelope` or `imported`. For `envelope`, `envelope_id` names the completed
 *   envelope and is **unique**: an envelope is the source of at most one instrument, which is
 *   also what makes recording a completion idempotent. Import adds its own nullable reference
 *   column beside this one; nothing here needs to change for it.
 * - `sequence` orders a contract's history, unique per contract.
 * - `attached_by_*` is the audit identity of whoever attached it, in the same three parts an
 *   audit event records its actor.
 *
 * Every foreign key is RESTRICT, per the no-cascade rule the memberships migration sets out:
 * nothing about a contract may be removed as a side effect of removing something else.
 * `dateTime` for the time columns, like the other recent tables, so no MySQL `TIMESTAMP`
 * default or MariaDB 10.6 `ON UPDATE` rule applies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contracts', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->string('title');
            $table->json('counterparties');
            $table->text('counterparty_search')->nullable();
            $table->string('reference', 191)->nullable();
            $table->string('status', 32)->default('active');
            $table->json('flags')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('legal_hold_at')->nullable();
            $table->string('legal_hold_reason', 500)->nullable();
            $table->string('legal_hold_by', 191)->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'reference']);
            $table->index(['workspace_id', 'status']);
            $table->index('ended_at');
            $table->index('legal_hold_at');
        });

        Schema::create('contract_instruments', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('contract_id')->constrained('contracts')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('kind', 32);
            $table->boolean('restates')->default(false);
            $table->string('source', 16);
            $table->foreignId('envelope_id')->nullable()->unique()->constrained('envelopes')->restrictOnDelete();
            $table->dateTime('executed_at')->nullable();
            $table->dateTime('effective_at')->nullable();
            $table->string('attached_by_type', 32);
            $table->string('attached_by_id', 191)->nullable();
            $table->string('attached_by_label', 191)->nullable();
            $table->dateTime('attached_at');
            $table->timestamps();

            $table->unique(['contract_id', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_instruments');
        Schema::dropIfExists('contracts');
    }
};

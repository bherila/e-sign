<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The durable record that the blob purge decided to destroy an envelope's bytes, and that it
 * finished (docs/operations/retention.md, "How retention and preservation are serialized").
 *
 * Written under the envelope's row lock, by a conditional update that re-states every
 * eligibility predicate, and committed before the first object is deleted. From then on the
 * decision is final: a later run resumes the deletes rather than re-deciding, and a legal hold
 * placed on the envelope is refused with the time destruction began instead of reporting a
 * preservation it cannot deliver.
 *
 * `purge_completed_at` is set once every object the decision named is gone, so a finished
 * purge is not planned again; a decision without it is one a later run resumes.
 *
 * Both nullable and unset for every existing row, so the previous release, which never reads it,
 * keeps working while this one deploys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('envelopes', function (Blueprint $table): void {
            $table->dateTime('purge_decided_at')->nullable()->after('legal_hold_by');
            $table->dateTime('purge_completed_at')->nullable()->after('purge_decided_at');
        });
    }

    public function down(): void
    {
        Schema::table('envelopes', function (Blueprint $table): void {
            $table->dropColumn(['purge_decided_at', 'purge_completed_at']);
        });
    }
};

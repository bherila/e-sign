<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `envelope_recipients.viewed_at`: when the recipient first opened the agreement, which is to say
 * first started a signing session (docs/delivery/envelope-events.md, "Viewed").
 *
 * It is what makes `signing_request.viewed` once per recipient without a lock: the session start
 * claims it with `UPDATE … WHERE viewed_at IS NULL`, and only the request that changed the row
 * publishes. A delivery fact like `invited_at` beside it, never read by the state machine.
 *
 * Additive and nullable, so the previous release ignores it; `dateTime` like the other recent
 * timestamp columns, so no MySQL `TIMESTAMP` default or range rule applies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('envelope_recipients', function (Blueprint $table): void {
            $table->dateTime('viewed_at')->nullable()->after('last_reminded_at');
        });
    }

    public function down(): void
    {
        Schema::table('envelope_recipients', function (Blueprint $table): void {
            $table->dropColumn('viewed_at');
        });
    }
};

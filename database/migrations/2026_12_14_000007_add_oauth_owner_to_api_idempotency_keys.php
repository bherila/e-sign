<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotency keys for callers that authenticate with an OAuth token instead of a service
 * credential (docs/api/native-v1.md, "Authentication").
 *
 * A key stays scoped to whoever presented it, never to the workspace, for the reason
 * `IdempotencyKey` gives: two callers generate their keys independently. For an OAuth caller
 * "whoever" is the grant — the person, the workspace they chose and the client they chose it
 * for — recorded as `oauth_owner`, a sha256 of the three. Exactly one of `credential_id` and
 * `oauth_owner` is set on every row, so the existing unique index keeps governing service
 * credentials and the new one governs OAuth grants; a NULL never collides in either.
 *
 * Rows are a day's operational scratch, so nothing is backfilled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_idempotency_keys', function (Blueprint $table): void {
            $table->unsignedBigInteger('credential_id')->nullable()->change();
            $table->string('oauth_owner', 64)->nullable()->after('credential_id');
            $table->unique(['oauth_owner', 'key']);
        });
    }

    public function down(): void
    {
        Schema::table('api_idempotency_keys', function (Blueprint $table): void {
            $table->dropUnique(['oauth_owner', 'key']);
            $table->dropColumn('oauth_owner');
        });
    }
};

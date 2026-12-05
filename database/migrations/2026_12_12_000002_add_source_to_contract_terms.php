<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a term entry's value came from (issue #230).
 *
 * `source` is `field_value` for a value read from a signed envelope's field through the field's
 * term role, with `source_field_id` naming the field in that envelope's field schema; null for a
 * value a person or an import gave. Nullable, so every entry written before reads as given by
 * hand, which is what it was. `contract_terms` stays append-only: these are written with the row
 * and never changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_terms', function (Blueprint $table): void {
            $table->string('source', 32)->nullable();
            $table->string('source_field_id', 191)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contract_terms', function (Blueprint $table): void {
            $table->dropColumn(['source', 'source_field_id']);
        });
    }
};

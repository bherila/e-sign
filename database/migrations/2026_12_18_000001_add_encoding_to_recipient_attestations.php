<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which attestation encoding each acceptance was hashed under, and the client-evidence digest
 * the newer one binds.
 *
 * `esign.attestation.v2` hashes `session_ref_sha256` and `client_evidence_sha256` where v1
 * hashed the raw session reference and client evidence, so a v2 digest can be recomputed from
 * an evidence export alone (App\Domain\Signing\Envelopes\AttestationDigest). A row has to say
 * which encoding it used, because a stored digest is never re-encoded.
 *
 * Expand-only and nullable on purpose. Every row written before this migration, and every row
 * the previous release writes while it still runs against the new schema, has both columns
 * null — and null *means* v1, which is exactly what those rows are. Nothing is backfilled:
 * there is nothing to backfill, and an attestation is append-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipient_attestations', function (Blueprint $table): void {
            $table->string('encoding', 32)->nullable()->after('attestation_sha256');
            $table->char('client_evidence_sha256', 64)->nullable()->after('client_evidence');
        });
    }

    public function down(): void
    {
        Schema::table('recipient_attestations', function (Blueprint $table): void {
            $table->dropColumn(['encoding', 'client_evidence_sha256']);
        });
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Importing agreements executed somewhere else (docs/contracts/README.md, "Importing").
 *
 * ## `contract_imported_records`
 *
 * One PDF kept byte for byte, plus what is known about where it came from. It is never parsed,
 * rendered, sealed or given a completion certificate, so nothing here describes a signature: the
 * embedded signatures are reported as `not_validated`, a constant rather than a column, because
 * this release never validates them.
 *
 * - `disk`/`path`/`sha256`/`bytes`: the stored object, under a content-addressed key
 *   (`contracts/{workspace}/imported/imported_pdf-{sha256}.pdf`), written and read back before the
 *   row exists. `sha256` is this application's own digest over the bytes.
 * - `source_system`/`source_id`: where the caller says it came from. **Unique per workspace**: it
 *   is what makes an import idempotent, and what makes re-running a manifest change nothing.
 * - `source_hash`/`source_hash_algorithm`: a digest the source system provided, if any, and
 *   `verification` what comparing it with our own bytes found: `matched`, `mismatched`, or
 *   `unverifiable` when the source gave none.
 * - `fingerprint`: the import request as it was first made, in a canonical form, so a repeat can
 *   be told apart from a conflicting one and the conflict can name what differs.
 * - `imported_by_*`/`imported_at`: the importer, in the three parts an audit event records.
 *
 * Immutable after it is written, enforced in the model as `artifacts` is, with one exception:
 * `bytes_purged_at`, set once when retention removes the bytes of a contract that ended long
 * enough ago. The row survives, like an artifact row does, as the record that the document existed
 * and what its digest was.
 *
 * ## `contract_import_uploads`
 *
 * Step one of an upload-first import: the row whose `public_id` is the `document_id` a caller is
 * given, and whose signed URL it PUTs the bytes to. The bytes go straight to the record's own
 * content-addressed key, so importing them copies nothing. `consumed_at` marks the one import an
 * upload may be used by.
 *
 * ## `contract_instruments.imported_record_id`
 *
 * The imported record an `imported` instrument is, beside `envelope_id` for one signed here.
 * Exactly one of the two is set, matching `source` (enforced in the model: a CHECK constraint
 * cannot be added to an existing table on SQLite). Unique, like `envelope_id`.
 *
 * RESTRICT foreign keys and `dateTime` columns, as in the other contracts migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_imported_records', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->string('disk', 64);
            $table->string('path', 512);
            $table->char('sha256', 64);
            $table->unsignedBigInteger('bytes');
            $table->string('file_name', 255)->nullable();
            // The idempotency key, compared byte for byte on every engine. MySQL and MariaDB
            // default to a case-folding collation, under which `AbC` and `abc` — two documents in
            // a case-sensitive source system — would collide in the unique index and in the
            // importer's look-up. The system name is exact too, so the whole key means the same
            // thing on SQLite and on a server. See binaryCollation() below.
            $table->string('source_system', 100)->collation($this->binaryCollation());
            $table->string('source_id', 191)->collation($this->binaryCollation());
            $table->string('source_hash', 128)->nullable();
            $table->string('source_hash_algorithm', 16)->nullable();
            $table->string('verification', 16);
            $table->string('note', 1000)->nullable();
            $table->json('fingerprint');
            $table->ulid('upload_id')->nullable();
            $table->string('imported_by_type', 32);
            $table->string('imported_by_id', 191)->nullable();
            $table->string('imported_by_label', 191)->nullable();
            $table->dateTime('imported_at');
            $table->dateTime('bytes_purged_at')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->unique(['workspace_id', 'source_system', 'source_id'], 'contract_imported_records_source_unique');
            $table->index('sha256');
        });

        Schema::create('contract_import_uploads', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->foreignId('service_credential_id')->nullable()->constrained('service_credentials')->nullOnDelete();
            $table->string('file_name', 255);
            $table->unsignedBigInteger('declared_bytes');
            $table->string('disk', 64)->nullable();
            $table->string('path', 512)->nullable();
            $table->char('sha256', 64)->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('uploaded_at')->nullable();
            $table->dateTime('consumed_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'expires_at']);
        });

        Schema::table('contract_instruments', function (Blueprint $table): void {
            $table->foreignId('imported_record_id')
                ->nullable()
                ->unique()
                ->constrained('contract_imported_records')
                ->restrictOnDelete();
        });
    }

    /**
     * Byte-for-byte comparison on MySQL and MariaDB, as for the other opaque ids
     * (2026_09_09_000002_create_envelope_recipients_table.php). SQLite already compares text
     * with BINARY by default, and has no utf8mb4_bin to name.
     */
    private function binaryCollation(): ?string
    {
        return in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? 'utf8mb4_bin'
            : null;
    }

    public function down(): void
    {
        Schema::table('contract_instruments', function (Blueprint $table): void {
            $table->dropForeign(['imported_record_id']);
            $table->dropUnique(['imported_record_id']);
            $table->dropColumn('imported_record_id');
        });

        Schema::dropIfExists('contract_import_uploads');
        Schema::dropIfExists('contract_imported_records');
    }
};

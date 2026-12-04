<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved drafts: a Markdown or LaTeX source with `{{ variable }}` placeholders, kept in a
 * workspace to render into a document again (docs/preparation/drafting.md).
 *
 * A draft is only its source. Rendering one makes a new Document through the ordinary intake;
 * nothing here points at a document, and editing a draft never changes a document already made
 * from it. Values are not stored: they are a sending's, not the draft's.
 *
 * Expand-only: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_drafts', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained('workspaces')->restrictOnDelete();
            $table->string('name', 200);
            $table->string('format', 16);
            $table->longText('source');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['workspace_id', 'deleted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_drafts');
    }
};

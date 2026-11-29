<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a workspace presents itself to the people it sends agreements to.
 *
 * One optional row per workspace. Every column is nullable and null means "use the deployment's
 * value" (App\Domain\Identity\Branding\BrandResolver), so a workspace with no row, or an empty
 * one, looks exactly as the deployment does today.
 *
 * The logo's bytes live on the private documents disk under `branding/`, addressed by their
 * SHA-256, and are streamed through the application like every other stored file
 * (docs/BLOB_STORAGE.md). The row records the key, digest and type; nothing points a browser at
 * the storage backend.
 *
 * Branding is presentation only. It never changes an agreement's content, an acceptance, or the
 * seal: the executed PDF is still sealed under the service's own certificate whatever a
 * workspace calls itself.
 *
 * Expand-only: a new table, read by code that treats its absence as "no branding".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_brandings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained('workspaces')->restrictOnDelete();

            // Shown to recipients in place of the workspace's own name: on signing pages, in
            // mail, and on the completion report.
            $table->string('display_name', 120)->nullable();

            $table->string('logo_storage_key', 191)->nullable();
            $table->char('logo_sha256', 64)->nullable()->index();
            $table->string('logo_mime_type', 32)->nullable();
            $table->unsignedSmallInteger('logo_width')->nullable();
            $table->unsignedSmallInteger('logo_height')->nullable();

            // The From *name*. The From address stays the deployment's verified sender, so a
            // workspace cannot make mail claim to come from a domain this service cannot send as.
            $table->string('email_from_name', 120)->nullable();
            $table->string('email_reply_to', 191)->nullable();

            // A contact line or footer shown to recipients. Plain text, never markup.
            $table->text('support_text')->nullable();

            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_brandings');
    }
};

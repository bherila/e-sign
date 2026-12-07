<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agent send requests (issue #252): an agent that may not send asks to, and a person approves or
 * declines in the app (App\Domain\Integration\SendRequests\SendRequests).
 *
 * One row per request. `state` is `pending` until one of approve, decline, expire or invalidate
 * settles it, under a lock on the row and a compare-and-swap on `state`, so exactly one of them
 * wins. `content_sha256` pins what was asked to be sent: the draft's documents, recipients,
 * fields and sender values, title and send settings
 * (App\Domain\Integration\SendRequests\SendRequestContent). An approval sends only that.
 *
 * `pending_envelope_id` holds the envelope's id while the request is pending and null once it is
 * settled. Its unique index is what keeps an envelope to one pending request on every supported
 * engine (NULLs never collide), so two agents asking at once cannot both open one.
 *
 * Who asked is a person and the OAuth client acting for them, or a service credential. The
 * client's name is copied, because a client can be deleted and the request must still say who
 * asked. A new table only, so the previous release runs against it unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('envelope_send_requests', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('envelope_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('pending_envelope_id')->nullable()->unique();
            $table->string('state', 16)->default('pending');
            $table->char('content_sha256', 64);
            $table->unsignedInteger('envelope_version');

            $table->string('requested_via', 8);
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('oauth_client_id', 191)->nullable();
            $table->string('oauth_client_name', 191)->nullable();
            $table->foreignId('service_credential_id')->nullable()->constrained('service_credentials')->nullOnDelete();
            $table->string('service_credential_label', 191)->nullable();

            $table->dateTime('requested_at');
            $table->dateTime('expires_at');
            $table->dateTime('settled_at')->nullable();
            $table->foreignId('settled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decline_reason', 500)->nullable();
            $table->string('invalidated_reason', 32)->nullable();
            $table->timestamps();

            $table->index(['envelope_id', 'id']);
            $table->index(['workspace_id', 'state']);
            $table->index(['state', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('envelope_send_requests');
    }
};

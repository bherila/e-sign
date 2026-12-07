<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The columns the agent OAuth server needs on Passport's tables (docs/api/mcp-v1.md,
 * "Connecting with OAuth").
 *
 * Two groups:
 *
 * - The ones `bherila/auth-laravel`'s authorization server writes: the protected resource a
 *   credential is bound to (`resource_uri`, RFC 8707), the client a refresh token belongs to
 *   after its access token row is purged, dynamic-registration bookkeeping on clients, and the
 *   identity-provider stamp that lets a provider-side sign-out end a person's agent tokens. The
 *   package ships these as migrations that add only absent columns; e-sign had no Passport
 *   tables when it took those, so they were no-ops here and the columns are added now, with
 *   the package's definitions.
 *
 * - `workspace_id`, e-sign's own: the one workspace a person chose on the consent screen. It
 *   travels from the authorization code to every access and refresh token minted from it, and
 *   it is the only place an OAuth caller's tenancy comes from — nothing the client sends later
 *   can change it. Nullable because Passport inserts the row; the application refuses a token
 *   without one. Indexed for revocation when a member is removed. Not a foreign key, like
 *   Passport's own `user_id`: a token row is short-lived scratch that must never be the
 *   reason a workspace row cannot be removed.
 */
return new class extends Migration
{
    private const array CREDENTIAL_TABLES = ['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens'];

    public function up(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->timestamp('dynamically_registered_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->json('scopes')->nullable();
        });

        foreach (self::CREDENTIAL_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->text('resource_uri')->nullable();
                $table->string('provider_subject', 191)->nullable();
                $table->unsignedBigInteger('provider_generation')->nullable();
                $table->unsignedInteger('provider_epoch')->nullable();
                $table->unsignedBigInteger('workspace_id')->nullable()->index();
            });
        }

        Schema::table('oauth_refresh_tokens', function (Blueprint $table): void {
            $table->string('client_id', 191)->nullable()->index();
            $table->string('provider_user_id', 191)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('oauth_refresh_tokens', function (Blueprint $table): void {
            $table->dropIndex(['client_id']);
            $table->dropIndex(['provider_user_id']);
            $table->dropColumn(['client_id', 'provider_user_id']);
        });

        foreach (self::CREDENTIAL_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropIndex(['workspace_id']);
                $table->dropColumn(['resource_uri', 'provider_subject', 'provider_generation', 'provider_epoch', 'workspace_id']);
            });
        }

        Schema::table('oauth_clients', function (Blueprint $table): void {
            $table->dropColumn(['dynamically_registered_at', 'last_used_at', 'scopes']);
        });
    }
};

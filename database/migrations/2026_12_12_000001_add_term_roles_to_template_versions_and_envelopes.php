<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Template field term roles (issue #230, docs/contracts/README.md, "Terms from signed field
 * values").
 *
 * - `template_versions.term_roles`: which field's value is which contract term, as an object of
 *   field id to role. Part of the version: written while it is a draft and frozen with it when it
 *   is published, like the field set beside it.
 * - `envelopes.field_term_roles`: the copy an envelope takes when it is created from a version,
 *   so the completed envelope knows each field's role without looking back at the template.
 *
 * Both are JSON and nullable, and null means "no roles": every version and envelope that exists
 * before this migration reads exactly as it did. Additive, so the previous release ignores them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('template_versions', function (Blueprint $table): void {
            $table->json('term_roles')->nullable();
        });

        Schema::table('envelopes', function (Blueprint $table): void {
            $table->json('field_term_roles')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('envelopes', function (Blueprint $table): void {
            $table->dropColumn('field_term_roles');
        });

        Schema::table('template_versions', function (Blueprint $table): void {
            $table->dropColumn('term_roles');
        });
    }
};

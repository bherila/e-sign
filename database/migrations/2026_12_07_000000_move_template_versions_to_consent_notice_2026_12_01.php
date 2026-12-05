<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Moves every template version to consent notice 2026-12-01, the notice this release shows.
 *
 * A template version's `consent_policy_version` names the notice its future agreements will show.
 * Nobody assents under a template, so this records no assent that did not happen. Without it, a
 * template published under 2026-09-01 could not be sent from until it was republished, because
 * an agreement records the release's notice or is refused (`consent_policy_outdated`).
 *
 * Agreements and attestations are untouched: they record what was shown or will be shown under
 * them, and that is evidence. The `preparation.template_version_published` audit events keep the
 * version each was published under.
 *
 * The literal is fixed here, not read from `ConsentPolicy::VERSION`, so the migration means the
 * same thing after a later notice change. `down()` does nothing: the earlier values are not kept,
 * and the previous release shows 2026-12-01 as well.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('template_versions')
            ->where('consent_policy_version', '!=', '2026-12-01')
            ->update(['consent_policy_version' => '2026-12-01']);
    }

    public function down(): void
    {
        // Nothing to restore.
    }
};

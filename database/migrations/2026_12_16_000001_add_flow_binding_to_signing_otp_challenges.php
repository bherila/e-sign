<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which authentication attempt a one-time code belongs to.
 *
 * A code used to be found by recipient and purpose alone, so a verification made in one browser
 * counted for any other browser, and for any later invitation link, for the rest of its
 * lifetime. `flow_hash` binds a challenge to the browser that asked for it (a keyed digest of
 * the random value in the `esign_otp_flow` cookie), and `invitation_id` binds a session-start
 * challenge to the link it was asked for from. Both are checked when the code is entered and
 * when a later resubmission relies on it (`App\Domain\Signing\Sessions\OtpChallenges`).
 *
 * `invitation_id` is a plain column rather than a foreign key, like `otp_challenge_ref` before
 * it: retention deletes challenges and invitations for an envelope in its own order, and a
 * constraint between them would add an ordering rule for no protection the lookup needs.
 *
 * Expand-only and nullable, so the previous release keeps running against the new schema. A
 * code that release issues carries no binding, and this release refuses to accept it: the
 * person asks for another code, which is the fail-closed answer for the few minutes a deploy
 * overlaps a ten-minute code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signing_otp_challenges', function (Blueprint $table): void {
            $table->char('flow_hash', 64)->nullable()->after('ip_hash');
            $table->unsignedBigInteger('invitation_id')->nullable()->after('flow_hash');
        });
    }

    public function down(): void
    {
        Schema::table('signing_otp_challenges', function (Blueprint $table): void {
            $table->dropColumn(['flow_hash', 'invitation_id']);
        });
    }
};

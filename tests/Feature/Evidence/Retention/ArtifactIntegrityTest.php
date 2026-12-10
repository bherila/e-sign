<?php

declare(strict_types=1);

namespace Tests\Feature\Evidence\Retention;

use App\Domain\Contracts\ContractLegalHold;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Delivery\Health\HealthStatus;
use App\Domain\Delivery\Health\Probes\ArtifactIntegrityProbe;
use App\Domain\Evidence\Contracts\ArtifactValidator;
use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Retention\ArtifactIntegrityVerifier;
use App\Domain\Evidence\Retention\ArtifactVerificationRun;
use App\Domain\Evidence\Retention\Inventory\RetentionExemption;
use App\Domain\Evidence\Retention\LegalHold;
use App\Domain\Evidence\Sealing\ValidationReport;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ContractScenario;
use Tests\Support\RetentionScenario;
use Tests\TestCase;

/**
 * Integrity verification: does the object still hash to what the row says, and does the
 * seal still validate over it?
 *
 * The tampering cases flip a byte and delete an object on the faked disk. That is a fair
 * model of what this check exists to catch, because the application has no other way to
 * distinguish bit rot, a half-restored bucket, and an object replaced out of band — in every
 * one of them the row is intact and the bytes are not what it describes.
 */
class ArtifactIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_clean_corpus_verifies_and_records_the_run(): void
    {
        RetentionScenario::finalized();

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain('3 artifact(s) checked')
            ->assertSuccessful();

        $run = ArtifactVerificationRun::lastCompleted();

        $this->assertNotNull($run);
        $this->assertTrue($run->passed);
        $this->assertSame(3, $run->artifacts_checked);
        $this->assertSame(0, $run->problemCount());
        $this->assertNull($run->findings);
    }

    public function test_a_flipped_byte_is_a_digest_mismatch_and_a_non_zero_exit(): void
    {
        RetentionScenario::finalized();

        $artifact = Artifact::query()->where('kind', ArtifactKind::EvidenceJson->value)->sole();
        $bytes = (string) Storage::disk('documents')->get($artifact->path);
        $bytes[10] = $bytes[10] === 'x' ? 'y' : 'x';
        Storage::disk('documents')->put($artifact->path, $bytes);

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain('does not match the recorded')
            ->assertFailed();

        $run = ArtifactVerificationRun::lastCompleted();

        $this->assertFalse($run->passed);
        $this->assertSame(1, $run->digest_mismatches);
        $this->assertSame(0, $run->missing_objects);
        $this->assertSame($artifact->public_id, $run->findings[0]['artifact']);
        $this->assertSame('digest_mismatch', $run->findings[0]['problem']);
    }

    public function test_tampering_with_the_executed_pdf_is_caught(): void
    {
        RetentionScenario::finalized();

        $artifact = Artifact::query()->where('kind', ArtifactKind::ExecutedPdf->value)->sole();
        $bytes = (string) Storage::disk('documents')->get($artifact->path);
        $offset = intdiv(strlen($bytes), 2);
        $bytes[$offset] = $bytes[$offset] === 'A' ? 'B' : 'A';
        Storage::disk('documents')->put($artifact->path, $bytes);

        $this->artisan('esign:artifacts:verify')->assertFailed();

        $this->assertSame(1, ArtifactVerificationRun::lastCompleted()->digest_mismatches);
    }

    public function test_a_missing_object_is_reported_and_fails(): void
    {
        RetentionScenario::finalized();

        $artifact = Artifact::query()->where('kind', ArtifactKind::CompletionReport->value)->sole();
        Storage::disk('documents')->delete($artifact->path);

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain('not present on its disk')
            ->assertFailed();

        $run = ArtifactVerificationRun::lastCompleted();

        $this->assertSame(1, $run->missing_objects);
        $this->assertSame('missing', $run->findings[0]['problem']);
    }

    // ---------------------------------------------------------------------------------
    // Soft-deleted, held and kept envelopes: verified until the purge decides (issue #278)
    // ---------------------------------------------------------------------------------

    /**
     * Soft deletion only schedules the bytes for the purge; inside the grace period it can be
     * undone. The artifacts are therefore read, not skipped, and the summary says so.
     */
    public function test_a_soft_deleted_envelope_inside_the_grace_period_is_checked_and_passes_when_intact(): void
    {
        $scenario = RetentionScenario::finalized();
        $this->softDelete($scenario->envelope, daysAgo: 1);

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain('3 artifact(s) checked')
            // One substring per line: a written line satisfies only one expectation.
            ->expectsOutputToContain('3 of them belong to soft-deleted envelopes with no purge decided (still retained, so checked). Exempt, not read: none.')
            ->assertSuccessful();

        $run = ArtifactVerificationRun::lastCompleted();
        $this->assertTrue($run->passed);
        $this->assertSame(3, $run->artifacts_checked);
    }

    public function test_a_missing_artifact_of_a_soft_deleted_envelope_inside_the_grace_period_fails(): void
    {
        $scenario = RetentionScenario::finalized();
        $artifact = $this->removeArtifact(ArtifactKind::CompletionReport);
        $this->softDelete($scenario->envelope, daysAgo: 1);

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain(sprintf(
                'artifact %s of envelope %s: The object is not present on its disk. [envelope soft-deleted at',
                $artifact->public_id,
                $scenario->envelope->public_id,
            ))
            ->expectsOutputToContain('soft-deleted envelope whose purge was never decided')
            ->assertFailed();

        $run = ArtifactVerificationRun::lastCompleted();
        $this->assertFalse($run->passed);
        $this->assertSame(1, $run->missing_objects);
        $this->assertSame($artifact->public_id, $run->findings[0]['artifact']);
        $this->assertSame($scenario->envelope->public_id, $run->findings[0]['envelope']);
        $this->assertTrue($run->findings[0]['envelope_soft_deleted']);
        $this->assertStringContainsString('no purge decided', $run->findings[0]['envelope_state']);

        // Verification records nothing about retention: no purge marker is inferred from absence.
        $this->assertNull(DB::table('envelopes')->where('id', $scenario->envelope->getKey())->value('purge_decided_at'));
    }

    public function test_a_corrupted_artifact_of_a_soft_deleted_envelope_is_a_digest_mismatch(): void
    {
        $scenario = RetentionScenario::finalized();
        $artifact = Artifact::query()->where('kind', ArtifactKind::EvidenceJson->value)->sole();
        Storage::disk('documents')->put($artifact->path, 'not the evidence document');
        $this->softDelete($scenario->envelope, daysAgo: 1);

        $this->artisan('esign:artifacts:verify')->assertFailed();

        $run = ArtifactVerificationRun::lastCompleted();
        $this->assertSame(1, $run->digest_mismatches);
        $this->assertSame('digest_mismatch', $run->findings[0]['problem']);
    }

    /** The hold stops the purge, so the bytes are promised for as long as it stands. */
    public function test_a_missing_artifact_of_a_held_soft_deleted_envelope_fails(): void
    {
        $scenario = RetentionScenario::finalized();
        $this->softDelete($scenario->envelope, daysAgo: 1);
        app(LegalHold::class)->place(Envelope::withTrashed()->findOrFail($scenario->envelope->getKey()), 'Synthetic preservation notice', AuditActor::console('test'));
        $this->removeArtifact(ArtifactKind::ExecutedPdf);

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain('envelope under legal hold')
            ->assertFailed();

        $this->assertSame(1, ArtifactVerificationRun::lastCompleted()->missing_objects);
    }

    public function test_a_missing_artifact_of_an_envelope_held_by_its_contract_fails(): void
    {
        $scenario = RetentionScenario::finalized();
        $contract = ContractScenario::contractFor($scenario->envelope->refresh());
        $this->softDelete($scenario->envelope, daysAgo: 1);
        app(ContractLegalHold::class)->place($contract->refresh(), 'Synthetic preservation notice', AuditActor::console('test'));
        $this->removeArtifact(ArtifactKind::EvidenceJson);

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain('held by a contract it belongs to')
            ->assertFailed();

        $this->assertSame(1, ArtifactVerificationRun::lastCompleted()->missing_objects);
    }

    /**
     * The envelope was swept, then its contract's terms were corrected so that it is back in
     * force: the purge would keep it, so its bytes must be there.
     */
    public function test_a_missing_artifact_of_a_soft_deleted_envelope_a_contract_keeps_again_fails(): void
    {
        $scenario = RetentionScenario::finalized();
        $contract = ContractScenario::contractFor($scenario->envelope->refresh());
        app(TermsRecorder::class)->set($contract->instruments()->firstOrFail(), [
            'term_end' => CarbonImmutable::now()->addDays(100)->toDateString(),
        ], 'Synthetic correction: the term was extended', AuditActor::console('test'));
        $this->assertNull($contract->refresh()->ended_at);
        $this->softDelete($scenario->envelope, daysAgo: 45);
        $this->removeArtifact(ArtifactKind::CompletionReport);

        $this->artisan('esign:artifacts:verify')->assertFailed();

        $this->assertSame(1, ArtifactVerificationRun::lastCompleted()->missing_objects);
    }

    /** Being eligible for the purge is not the purge: only the recorded decision exempts. */
    public function test_a_missing_artifact_past_the_grace_period_without_a_decision_fails(): void
    {
        $scenario = RetentionScenario::finalized();
        $this->softDelete($scenario->envelope, daysAgo: 400);
        $this->removeArtifact(ArtifactKind::ExecutedPdf);

        $this->artisan('esign:artifacts:verify')->assertFailed();

        $this->assertSame(1, ArtifactVerificationRun::lastCompleted()->missing_objects);
    }

    /**
     * A soft-deleted executed PDF still gets the seal check, not only the digest: a validator
     * that refuses every seal must produce an invalid-signature finding for it.
     */
    public function test_a_retained_soft_deleted_executed_pdf_is_seal_validated(): void
    {
        $scenario = RetentionScenario::finalized();
        $this->softDelete($scenario->envelope, daysAgo: 1);

        app()->instance(ArtifactValidator::class, new class implements ArtifactValidator
        {
            public function validate(string $pdf): ValidationReport
            {
                return ValidationReport::unreadable(['synthetic: the seal does not validate']);
            }
        });

        $run = app(ArtifactIntegrityVerifier::class)->verify();

        $this->assertSame(1, $run->invalid_signatures);
        $this->assertSame(0, $run->digest_mismatches);
        $this->assertSame(ArtifactKind::ExecutedPdf->value, $run->findings[0]['kind']);
    }

    // ---------------------------------------------------------------------------------
    // Explicit exemptions: a recorded purge decision, an unpublished row
    // ---------------------------------------------------------------------------------

    /** @return array<string, array{bool}> */
    public static function purgeProgress(): array
    {
        return ['interrupted purge' => [false], 'finished purge' => [true]];
    }

    #[DataProvider('purgeProgress')]
    public function test_artifacts_of_a_decided_purge_are_exempt_whether_or_not_it_finished(bool $completed): void
    {
        $scenario = RetentionScenario::finalized();
        $this->softDelete($scenario->envelope, daysAgo: 45);
        DB::table('envelopes')->where('id', $scenario->envelope->getKey())->update([
            'purge_decided_at' => RetentionScenario::daysAgo(1)->toDateTimeString(),
            'purge_completed_at' => $completed ? RetentionScenario::daysAgo(1)->toDateTimeString() : null,
        ]);
        // An interrupted purge may have removed only some of them.
        $this->removeArtifact(ArtifactKind::ExecutedPdf);
        if ($completed) {
            $this->removeArtifact(ArtifactKind::CompletionReport);
            $this->removeArtifact(ArtifactKind::EvidenceJson);
        }

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain('0 artifact(s) checked')
            ->expectsOutputToContain('Exempt, not read: 3 envelope artifacts purged or being purged.')
            ->assertSuccessful();

        $run = app(ArtifactIntegrityVerifier::class)->verify();
        $this->assertTrue($run->passed);
        $this->assertSame([RetentionExemption::PurgeDecided->value => 3], $run->exemptions);
    }

    /** Clearing `deleted_at` by hand does not undo a decision: the purge finishes it. */
    public function test_a_decided_purge_stays_exempt_after_deleted_at_is_cleared(): void
    {
        $scenario = RetentionScenario::finalized();
        $this->softDelete($scenario->envelope, daysAgo: 45);
        DB::table('envelopes')->where('id', $scenario->envelope->getKey())->update([
            'purge_decided_at' => RetentionScenario::daysAgo(1)->toDateTimeString(),
            'deleted_at' => null,
        ]);
        $this->removeArtifact(ArtifactKind::ExecutedPdf);

        $run = app(ArtifactIntegrityVerifier::class)->verify();

        $this->assertTrue($run->passed);
        $this->assertSame(0, $run->artifacts_checked);
        $this->assertSame([RetentionExemption::PurgeDecided->value => 3], $run->exemptions);
    }

    public function test_an_unpublished_artifact_is_exempt_and_counted(): void
    {
        $scenario = RetentionScenario::finalized();
        $this->insertUnpublishedArtifact($scenario->envelope);

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain('3 artifact(s) checked')
            ->expectsOutputToContain('Exempt, not read: 1 artifact never published.')
            ->assertSuccessful();
    }

    public function test_the_workspace_and_since_filters_narrow_the_run_and_are_recorded(): void
    {
        $scenario = RetentionScenario::finalized();
        $workspace = $scenario->signing->workspace->public_id;

        $this->artisan('esign:artifacts:verify', ['--workspace' => $workspace])->assertSuccessful();

        $run = ArtifactVerificationRun::lastCompleted();
        $this->assertSame($workspace, $run->workspace_public_id);
        $this->assertSame(3, $run->artifacts_checked);

        // Nothing was published tomorrow.
        $this->artisan('esign:artifacts:verify', ['--since' => CarbonImmutable::now()->addDay()->toDateString()])
            ->expectsOutputToContain('0 artifact(s) checked')
            ->assertSuccessful();

        $this->assertNotNull(ArtifactVerificationRun::lastCompleted()->published_since);
    }

    public function test_the_command_refuses_an_unknown_workspace_or_an_unreadable_since(): void
    {
        $this->artisan('esign:artifacts:verify', ['--workspace' => 'nope'])->assertExitCode(2);
        $this->artisan('esign:artifacts:verify', ['--since' => 'the day before whenever'])->assertExitCode(2);
    }

    // ---------------------------------------------------------------------------------
    // The readiness probe
    // ---------------------------------------------------------------------------------

    public function test_the_probe_warns_when_no_verification_has_ever_completed(): void
    {
        $result = (new ArtifactIntegrityProbe)->check();

        $this->assertSame(HealthStatus::Warn, $result->status);
        $this->assertStringContainsString('No artifact integrity verification', $result->message);
    }

    public function test_the_probe_is_ok_after_a_recent_passing_run(): void
    {
        RetentionScenario::finalized();
        app(ArtifactIntegrityVerifier::class)->verify();

        $result = (new ArtifactIntegrityProbe)->check();

        $this->assertSame(HealthStatus::Ok, $result->status);
        $this->assertStringContainsString('no mismatches', $result->message);
    }

    public function test_the_probe_warns_when_the_last_passing_run_is_older_than_eight_days(): void
    {
        RetentionScenario::finalized();
        $run = app(ArtifactIntegrityVerifier::class)->verify();

        RetentionScenario::backdate('artifact_verification_runs', (int) $run->getKey(), [
            'started_at' => RetentionScenario::daysAgo(9),
            'finished_at' => RetentionScenario::daysAgo(9),
        ]);

        $result = (new ArtifactIntegrityProbe)->check();

        $this->assertSame(HealthStatus::Warn, $result->status);
        $this->assertStringContainsString('may not be running', $result->message);
    }

    public function test_the_probe_fails_when_the_last_run_found_a_mismatch(): void
    {
        RetentionScenario::finalized();

        $artifact = Artifact::query()->where('kind', ArtifactKind::EvidenceJson->value)->sole();
        Storage::disk('documents')->put($artifact->path, 'not the evidence document');

        app(ArtifactIntegrityVerifier::class)->verify();

        $result = (new ArtifactIntegrityProbe)->check();

        $this->assertSame(HealthStatus::Fail, $result->status);
        $this->assertStringContainsString('1 digest mismatch', $result->message);
    }

    public function test_the_probe_message_never_names_an_envelope_or_a_storage_key(): void
    {
        $scenario = RetentionScenario::finalized();

        $artifact = Artifact::query()->where('kind', ArtifactKind::EvidenceJson->value)->sole();
        Storage::disk('documents')->put($artifact->path, 'tampered');

        app(ArtifactIntegrityVerifier::class)->verify();

        $message = (new ArtifactIntegrityProbe)->check()->message;

        $this->assertStringNotContainsString($artifact->path, $message);
        $this->assertStringNotContainsString($scenario->envelope->public_id, $message);
        $this->assertStringNotContainsString($scenario->envelope->title, $message);
    }

    public function test_the_probe_is_registered_on_the_readiness_endpoint(): void
    {
        config(['esign.health_token' => 'synthetic-health-token']);

        $response = $this->withHeaders(['Authorization' => 'Bearer synthetic-health-token'])
            ->getJson('/health/ready');

        $response->assertJsonStructure(['probes' => ['artifact_integrity' => ['status', 'message']]]);
    }

    // ---------------------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------------------

    /** Soft-delete the envelope as the executed-documents pass does, `$daysAgo` days ago. */
    private function softDelete(Envelope $envelope, int $daysAgo): void
    {
        $envelope->refresh()->delete();
        RetentionScenario::softDeletedDaysAgo($envelope, $daysAgo);
    }

    private function removeArtifact(ArtifactKind $kind): Artifact
    {
        $artifact = Artifact::query()->where('kind', $kind->value)->sole();
        Storage::disk('documents')->delete($artifact->path);

        return $artifact;
    }

    /** A row that was never published, naming an object that was never written. */
    private function insertUnpublishedArtifact(Envelope $envelope): void
    {
        DB::table('artifacts')->insert([
            'public_id' => (string) Str::ulid(),
            'envelope_id' => $envelope->getKey(),
            'kind' => ArtifactKind::EvidenceJson->value,
            'slot' => 9,
            'disk' => 'documents',
            'path' => 'envelopes/synthetic/unpublished.json',
            'sha256' => hash('sha256', 'synthetic unpublished'),
            'bytes' => 21,
            'generation' => 1,
            'published_at' => null,
            'created_at' => now(),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ImportedRecord;
use App\Domain\Delivery\Health\HealthStatus;
use App\Domain\Delivery\Health\Probes\ArtifactIntegrityProbe;
use App\Domain\Evidence\Retention\ArtifactIntegrityVerifier;
use App\Domain\Evidence\Retention\ArtifactVerificationRun;
use App\Domain\Identity\Credentials\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * `esign:artifacts:verify` re-reads imported contract documents as well as published artifacts:
 * one that is missing or no longer hashes to its recorded digest fails the run, is counted with
 * the artifacts' problems and named in the findings; intact ones pass; one whose bytes retention
 * removed is not checked.
 */
final class ImportedDocumentIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
    }

    public function test_intact_imported_documents_pass(): void
    {
        $this->import('INTACT-1');
        $this->import('INTACT-2');

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain('2 artifact(s) checked, 2 of them imported contract document(s): 0 digest mismatch(es)')
            ->assertSuccessful();

        $run = ArtifactVerificationRun::lastCompleted();
        $this->assertNotNull($run);
        $this->assertTrue($run->passed);
        $this->assertSame(2, $run->artifacts_checked);
        $this->assertNull($run->findings);
    }

    public function test_a_corrupted_imported_document_is_a_digest_mismatch_and_fails_the_run(): void
    {
        $record = $this->import('CORRUPTED');
        $this->import('UNTOUCHED');

        $bytes = (string) Storage::disk('documents')->get($record->path);
        $bytes[12] = $bytes[12] === 'x' ? 'y' : 'x';
        Storage::disk('documents')->put($record->path, $bytes);

        $contract = $this->contractOf($record);

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain('imported_pdf document '.$record->public_id.' of contract '.$contract->public_id.': Recomputed SHA-256')
            ->assertFailed();

        $run = ArtifactVerificationRun::lastCompleted();
        $this->assertFalse($run->passed);
        $this->assertSame(2, $run->artifacts_checked);
        $this->assertSame(1, $run->digest_mismatches);
        $this->assertSame(0, $run->missing_objects);
        // Compared without regard to key order: MySQL's JSON column stores object keys sorted.
        $this->assertEqualsCanonicalizing([
            'document' => $record->public_id,
            'contract' => $contract->public_id,
            'workspace' => $this->scenario->workspace->public_id,
            'kind' => 'imported_pdf',
            'problem' => 'digest_mismatch',
        ], array_diff_key($run->findings[0], ['detail' => true]));

        // The finding names identifiers and digests, never the storage key.
        $this->assertStringNotContainsString($record->path, json_encode($run->findings, JSON_THROW_ON_ERROR));
    }

    public function test_a_run_that_leaves_out_imported_documents_is_not_recorded_over_one_that_read_them(): void
    {
        $record = $this->import('CORRUPTED');
        $bytes = (string) Storage::disk('documents')->get($record->path);
        $bytes[12] = $bytes[12] === 'x' ? 'y' : 'x';
        Storage::disk('documents')->put($record->path, $bytes);

        $this->artisan('esign:artifacts:verify')->assertFailed();
        $failed = ArtifactVerificationRun::lastCompleted();

        // The restore drill re-reads imported documents through its inventory and asks the
        // verifier for published artifacts only. That run passes, but it did not look at the
        // corrupted document, so it must not become the verdict the readiness probe reads.
        $partial = app(ArtifactIntegrityVerifier::class)->verify(storedDocuments: false);

        $this->assertTrue($partial->passed);
        $this->assertSame(0, $partial->artifacts_checked);
        $this->assertSame(1, ArtifactVerificationRun::query()->count());
        $this->assertTrue($failed->is(ArtifactVerificationRun::lastCompleted()));
        $this->assertSame(HealthStatus::Fail, (new ArtifactIntegrityProbe)->check()->status);
    }

    public function test_a_missing_imported_document_is_reported_and_fails_the_run(): void
    {
        $record = $this->import('MISSING');
        Storage::disk('documents')->delete($record->path);

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain('not present on its disk')
            ->assertFailed();

        $run = ArtifactVerificationRun::lastCompleted();
        $this->assertSame(1, $run->missing_objects);
        $this->assertSame('missing', $run->findings[0]['problem']);
        $this->assertSame($record->public_id, $run->findings[0]['document']);
    }

    public function test_a_document_whose_bytes_retention_removed_is_not_checked(): void
    {
        $record = $this->import('PURGED');
        Storage::disk('documents')->delete($record->path);
        DB::table('contract_imported_records')->where('id', $record->getKey())->update(['bytes_purged_at' => CarbonImmutable::now()]);

        $this->artisan('esign:artifacts:verify')
            ->expectsOutputToContain('0 artifact(s) checked')
            ->assertSuccessful();
    }

    public function test_the_filters_narrow_imported_documents_too(): void
    {
        $record = $this->import('FILTERED');
        Storage::disk('documents')->delete($record->path);

        // Another workspace's run does not look at it.
        $other = NativeApiScenario::create();
        $this->artisan('esign:artifacts:verify', ['--workspace' => $other->workspace->public_id])
            ->expectsOutputToContain('0 artifact(s) checked')
            ->assertSuccessful();

        // Nor does one limited to what was stored after it.
        $this->artisan('esign:artifacts:verify', ['--since' => '2026-06-16'])
            ->expectsOutputToContain('0 artifact(s) checked')
            ->assertSuccessful();

        // Nor one about a seal key: nothing sealed an imported document.
        $this->artisan('esign:artifacts:verify', ['--key-id' => 'seal-test'])
            ->expectsOutputToContain('0 artifact(s) checked')
            ->assertSuccessful();

        $this->artisan('esign:artifacts:verify', ['--workspace' => $this->scenario->workspace->public_id])
            ->assertFailed();
    }

    private function import(string $reference): ImportedRecord
    {
        $this->postJson(
            '/api/v1/contracts/import',
            ImportScenario::body($reference, ['contract_reference' => $reference]),
            NativeApiScenario::headers($this->scenario->credential([Scope::ContractsWrite])),
        )->assertCreated();

        return ImportedRecord::query()->where('source_id', $reference)->sole();
    }

    private function contractOf(ImportedRecord $record): Contract
    {
        return $record->instrument()->firstOrFail()->contract()->firstOrFail();
    }
}

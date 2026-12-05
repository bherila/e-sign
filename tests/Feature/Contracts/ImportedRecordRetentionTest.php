<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\ContractLegalHold;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ImportedRecord;
use App\Domain\Contracts\Retention\ImportedRecordRetention;
use App\Domain\Evidence\Retention\RetentionPolicy;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\Scope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ImportScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * Imported documents follow their contract's end and its legal hold, as an envelope's executed
 * PDF does: the window plus the purge grace period counts from `ended_at`, a contract that has not
 * ended keeps everything, a hold keeps everything, and the record outlives its bytes.
 */
final class ImportedRecordRetentionTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        config([
            'esign.contracts.timezone' => 'UTC',
            'esign.retention.executed_documents_days' => 365,
            'esign.retention.purge_grace_days' => 30,
        ]);
        // The cutoff is 2025-06-15 less 30 days of grace: 2025-05-16.
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
    }

    public function test_only_documents_of_contracts_that_ended_beyond_the_window_and_are_not_held_are_removed(): void
    {
        $long = $this->importEnding('LONG', '2025-03-31');
        $recent = $this->importEnding('RECENT', '2025-12-31');
        $active = $this->importEnding('ACTIVE', '2027-01-31');
        $held = $this->importEnding('HELD', '2025-03-31');
        app(ContractLegalHold::class)->place($this->contract('HELD'), 'Synthetic litigation hold', AuditActor::console('test'));

        $plan = $this->retention()->plan($this->policy());

        $this->assertSame('2025-05-16T12:00:00+00:00', $plan['cutoff']);
        $this->assertSame([$long->public_id], array_column($plan['records'], 'record'));
        $this->assertSame(1, $plan['held']);

        $result = $this->retention()->purge($plan, $this->policy(), AuditActor::console('test'));

        $this->assertEquals(['purged' => 1, 'objects_removed' => 1, 'shared_kept' => 0, 'waiting_for_upload' => 0, 'skipped' => 0, 'failed' => 0], $result);

        $long->refresh();
        $this->assertNotNull($long->bytes_purged_at);
        $this->assertFalse(Storage::disk('documents')->exists($long->path));
        $this->assertSame(hash('sha256', ImportScenario::pdf('LONG')), $long->sha256);

        foreach ([$recent, $active, $held] as $kept) {
            $this->assertNull($kept->refresh()->bytes_purged_at);
            $this->assertTrue(Storage::disk('documents')->exists($kept->path));
        }

        $event = AuditEvent::query()->where('action', ImportedRecordRetention::PURGED)->sole();
        $this->assertSame($long->public_id, $event->payload['imported_record']);
        $this->assertTrue($event->payload['object_removed']);

        // The record stays readable; its bytes are gone.
        $instrument = $long->instrument()->firstOrFail();
        $contract = $instrument->contract()->firstOrFail();
        $headers = NativeApiScenario::headers($this->scenario->credential([Scope::ContractsRead]));

        $this->getJson('/api/v1/contracts/'.$contract->public_id, $headers)
            ->assertOk()
            ->assertJsonPath('instruments.0.imported_record.sha256', $long->sha256)
            ->assertJsonPath('instruments.0.imported_record.bytes_purged_at', $long->bytes_purged_at?->toIso8601String());

        $this->get('/api/v1/contracts/'.$contract->public_id.'/instruments/'.$instrument->public_id.'/document', $headers)
            ->assertNotFound();

        // Run again: nothing left to do.
        $this->assertSame([], $this->retention()->plan($this->policy())['records']);
    }

    public function test_released_hold_lets_the_document_go_and_a_hold_placed_after_the_plan_keeps_it(): void
    {
        $record = $this->importEnding('LATE-HOLD', '2025-03-31');
        $plan = $this->retention()->plan($this->policy());
        $this->assertCount(1, $plan['records']);

        $holds = app(ContractLegalHold::class);
        $holds->place($this->contract('LATE-HOLD'), 'Arrived after the report', AuditActor::console('test'));

        $result = $this->retention()->purge($plan, $this->policy(), AuditActor::console('test'));

        $this->assertSame(1, $result['skipped']);
        $this->assertSame(0, $result['purged']);
        $this->assertTrue(Storage::disk('documents')->exists($record->path));

        $holds->release($this->contract('LATE-HOLD'), 'Released', AuditActor::console('test'));

        $this->assertSame(1, $this->retention()->purge($this->retention()->plan($this->policy()), $this->policy(), AuditActor::console('test'))['purged']);
        $this->assertFalse(Storage::disk('documents')->exists($record->path));
    }

    public function test_an_object_another_kept_record_names_is_not_removed(): void
    {
        $pdf = ImportScenario::pdf('shared bytes');
        $ended = $this->importEnding('SHARED-ENDED', '2025-03-31', $pdf);
        $kept = $this->importEnding('SHARED-ACTIVE', '2027-01-31', $pdf);
        $this->assertSame($ended->path, $kept->path);

        $result = $this->retention()->purge($this->retention()->plan($this->policy()), $this->policy(), AuditActor::console('test'));

        $this->assertSame(1, $result['purged']);
        $this->assertSame(1, $result['shared_kept']);
        $this->assertSame(0, $result['objects_removed']);
        $this->assertNotNull($ended->refresh()->bytes_purged_at);
        $this->assertTrue(Storage::disk('documents')->exists($kept->path));
    }

    public function test_a_shared_object_stays_until_its_last_reference_is_purged_and_a_later_hold_keeps_it(): void
    {
        $pdf = ImportScenario::pdf('shared by two ended contracts');
        $first = $this->importEnding('SHARED-A', '2025-03-31', $pdf);
        $second = $this->importEnding('SHARED-B', '2025-04-30', $pdf);
        $plan = $this->retention()->plan($this->policy());
        $this->assertSame([$first->public_id, $second->public_id], array_column($plan['records'], 'record'));

        // The first record goes on its own: the second still names the object, so it stays.
        $onlyFirst = ['records' => array_values(array_filter($plan['records'], static fn (array $planned): bool => $planned['record'] === $first->public_id))] + $plan;
        $result = $this->retention()->purge($onlyFirst, $this->policy(), AuditActor::console('test'));

        $this->assertSame(['purged' => 1, 'objects_removed' => 0, 'shared_kept' => 1, 'waiting_for_upload' => 0, 'skipped' => 0, 'failed' => 0], $result);
        $this->assertNotNull($first->refresh()->bytes_purged_at);
        $this->assertTrue(Storage::disk('documents')->exists($second->path));

        // A purged record reads as purged even though its bytes are still there for another one.
        $instrument = $first->instrument()->firstOrFail();
        $headers = NativeApiScenario::headers($this->scenario->credential([Scope::ContractsRead]));
        $this->get('/api/v1/contracts/'.$instrument->contract()->firstOrFail()->public_id.'/instruments/'.$instrument->public_id.'/document', $headers)
            ->assertNotFound()
            ->assertJsonPath('error.message', 'Retention removed this imported document after its contract ended. Its record, digest included, remains.');

        // A hold arrives on the second contract before its own purge: its bytes survive.
        app(ContractLegalHold::class)->place($this->contract('SHARED-B'), 'Synthetic hold', AuditActor::console('test'));
        $result = $this->retention()->purge($plan, $this->policy(), AuditActor::console('test'));

        $this->assertSame(2, $result['skipped']);
        $this->assertSame(0, $result['objects_removed']);
        $this->assertNull($second->refresh()->bytes_purged_at);
        $this->assertSame($pdf, Storage::disk('documents')->get($second->path));

        // Released, the last reference goes and takes the object with it.
        app(ContractLegalHold::class)->release($this->contract('SHARED-B'), 'Released', AuditActor::console('test'));
        $result = $this->retention()->purge($this->retention()->plan($this->policy()), $this->policy(), AuditActor::console('test'));

        $this->assertSame(['purged' => 1, 'objects_removed' => 1, 'shared_kept' => 0, 'waiting_for_upload' => 0, 'skipped' => 0, 'failed' => 0], $result);
        $this->assertFalse(Storage::disk('documents')->exists($second->path));
    }

    public function test_an_object_a_usable_upload_still_needs_is_not_removed(): void
    {
        $pdf = ImportScenario::pdf('uploaded and imported');
        $ended = $this->importEnding('UPLOAD-ENDED', '2025-03-31', $pdf);
        $issued = $this->uploadOnly($pdf);

        // The last record whose bytes the upload also names is left as it was: still eligible.
        $result = $this->retention()->purge($this->retention()->plan($this->policy()), $this->policy(), AuditActor::console('test'));

        $this->assertSame(['purged' => 0, 'objects_removed' => 0, 'shared_kept' => 0, 'waiting_for_upload' => 1, 'skipped' => 0, 'failed' => 0], $result);
        $this->assertNull($ended->refresh()->bytes_purged_at);
        $this->assertTrue(Storage::disk('documents')->exists($ended->path));

        // The upload is still good for the import it was made for.
        $headers = NativeApiScenario::headers($this->scenario->credential([Scope::ContractsWrite]));
        $this->postJson('/api/v1/contracts/import', ['document_id' => $issued->json('document_id')] + array_diff_key(
            ImportScenario::body('UPLOAD-LATER', ['contract_reference' => 'UPLOAD-LATER']),
            ['document' => true],
        ), $headers)->assertCreated();

        // Imported, the upload became a record of its own that holds the bytes: the ended record goes.
        $result = $this->retention()->purge($this->retention()->plan($this->policy()), $this->policy(), AuditActor::console('test'));

        $this->assertSame(['purged' => 1, 'objects_removed' => 0, 'shared_kept' => 1, 'waiting_for_upload' => 0, 'skipped' => 0, 'failed' => 0], $result);
        $this->assertNotNull($ended->refresh()->bytes_purged_at);
        $this->assertSame($pdf, Storage::disk('documents')->get($ended->path));
    }

    public function test_an_object_an_expired_upload_named_is_removed_on_a_later_run(): void
    {
        $pdf = ImportScenario::pdf('uploaded and never imported');
        $ended = $this->importEnding('UPLOAD-ABANDONED', '2025-03-31', $pdf);
        $this->uploadOnly($pdf);

        $first = $this->retention()->purge($this->retention()->plan($this->policy()), $this->policy(), AuditActor::console('test'));
        $this->assertSame(1, $first['waiting_for_upload']);
        $this->assertTrue(Storage::disk('documents')->exists($ended->path));

        // The upload expires unused. The record was never marked, so the next run plans it again
        // and the object goes with it.
        $this->travel(2)->days();
        $plan = $this->retention()->plan($this->policy());
        $this->assertSame([$ended->public_id], array_column($plan['records'], 'record'));
        $result = $this->retention()->purge($plan, $this->policy(), AuditActor::console('test'));

        $this->assertSame(['purged' => 1, 'objects_removed' => 1, 'shared_kept' => 0, 'waiting_for_upload' => 0, 'skipped' => 0, 'failed' => 0], $result);
        $this->assertNotNull($ended->refresh()->bytes_purged_at);
        $this->assertFalse(Storage::disk('documents')->exists($ended->path));
    }

    private function uploadOnly(string $pdf): TestResponse
    {
        $headers = NativeApiScenario::headers($this->scenario->credential([Scope::ContractsWrite]));
        $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'same.pdf', 'file_size' => strlen($pdf)], $headers)->assertCreated();
        $this->call('PUT', (string) $issued->json('upload_url'), [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)->assertOk();

        return $issued;
    }

    public function test_without_a_window_nothing_is_ever_removed(): void
    {
        config(['esign.retention.executed_documents_days' => null]);
        $record = $this->importEnding('NO-WINDOW', '2020-03-31', null, '2019-01-01');

        $this->artisan('esign:contracts:purge-imported', ['--apply' => true])
            ->expectsOutputToContain('nothing is removed')
            ->assertSuccessful();

        $this->assertNull($record->refresh()->bytes_purged_at);
    }

    public function test_the_command_reports_by_default_and_removes_with_apply(): void
    {
        $record = $this->importEnding('CMD', '2025-03-31');

        $this->artisan('esign:contracts:purge-imported')
            ->expectsOutputToContain('1 imported document(s) eligible.')
            ->expectsOutputToContain('Report only.')
            ->assertSuccessful();

        $this->assertNull($record->refresh()->bytes_purged_at);

        $this->artisan('esign:contracts:purge-imported', ['--apply' => true])
            ->expectsOutputToContain('Purged 1 record(s)')
            ->assertSuccessful();

        $this->assertNotNull($record->refresh()->bytes_purged_at);
    }

    public function test_envelope_housekeeping_never_touches_an_imported_document(): void
    {
        $record = $this->importEnding('HOUSEKEEPING', '2025-03-31');
        $this->travel(30)->days();

        $this->artisan('esign:artifacts:prune-staging', ['--apply' => true])->assertSuccessful();
        $this->artisan('esign:retention:purge-blobs', ['--force' => true])->assertSuccessful();

        $this->assertTrue(Storage::disk('documents')->exists($record->path));
        $this->assertNull($record->refresh()->bytes_purged_at);
    }

    public function test_an_imported_record_cannot_be_rewritten_or_deleted(): void
    {
        $record = $this->importEnding('IMMUTABLE', '2027-01-31');

        try {
            $record->source_id = 'changed';
            $record->save();
            $this->fail('An imported record was rewritten.');
        } catch (\RuntimeException) {
            $this->assertSame('IMMUTABLE', $record->refresh()->source_id);
        }

        $this->expectException(\RuntimeException::class);
        $record->delete();
    }

    private function importEnding(string $reference, string $termEnd, ?string $pdf = null, string $executed = '2025-01-10'): ImportedRecord
    {
        $this->postJson('/api/v1/contracts/import', ImportScenario::body($reference, [
            'contract_reference' => $reference,
            'executed_date' => $executed,
            'effective_date' => $executed,
            'terms' => ['term_end' => $termEnd, 'auto_renew' => false],
        ], $pdf ?? ImportScenario::pdf($reference)), NativeApiScenario::headers($this->scenario->credential([Scope::ContractsWrite])))
            ->assertCreated();

        return ImportedRecord::query()->where('source_id', $reference)->sole();
    }

    private function contract(string $reference): Contract
    {
        return Contract::query()->where('reference', $reference)->sole();
    }

    private function retention(): ImportedRecordRetention
    {
        return app(ImportedRecordRetention::class);
    }

    private function policy(): RetentionPolicy
    {
        return RetentionPolicy::fromConfig(config());
    }
}

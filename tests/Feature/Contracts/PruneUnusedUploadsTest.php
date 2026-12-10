<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\Import\ImportedDocuments;
use App\Domain\Contracts\Import\UnusedUploadPruner;
use App\Domain\Contracts\Models\ContractImportUpload;
use App\Domain\Contracts\Models\ImportedRecord;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStorageKey;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\Exceptions\ArtifactStorageException;
use App\Domain\Identity\Credentials\Scope;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportScenario;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * `esign:contracts:prune-uploads`: an upload-first upload that was never imported goes, row and
 * file, once it has been expired for the grace period; a recent one, a used one, and a file
 * something else still names stay.
 */
final class PruneUnusedUploadsTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('documents');
        config(['esign.contracts.unused_upload_grace_days' => 7]);
        $this->travelTo(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
        $this->scenario = NativeApiScenario::create();
    }

    public function test_an_upload_never_used_is_removed_with_its_file_once_expired_past_the_grace_period(): void
    {
        $upload = $this->upload(ImportScenario::pdf('abandoned'));
        $this->assertTrue(Storage::disk('documents')->exists((string) $upload->path));

        // Expires 24 hours after it was requested; seven days of grace after that.
        $this->travel(24 + 7 * 24 + 1)->hours();

        $this->artisan('esign:contracts:prune-uploads')
            ->expectsOutputToContain(': 1 file(s) deleted, 0 file(s) kept')
            ->assertSuccessful();

        $this->assertNull(ContractImportUpload::query()->find($upload->getKey()));
        $this->assertFalse(Storage::disk('documents')->exists((string) $upload->path));

        // Idempotent: nothing left the second time.
        $this->assertSame(
            ['uploads_removed' => 0, 'objects_removed' => 0, 'objects_kept' => 0, 'skipped' => 0, 'failed' => 0],
            app(UnusedUploadPruner::class)->prune(),
        );
    }

    public function test_an_upload_inside_the_grace_period_or_not_yet_expired_is_kept(): void
    {
        $fresh = $this->upload(ImportScenario::pdf('still usable'));
        $this->travel(3)->days();
        $expired = $this->upload(ImportScenario::pdf('expired recently'));
        $this->travel(2)->days();

        // $fresh expired four days ago, $expired one day ago: both inside the seven days.
        $this->artisan('esign:contracts:prune-uploads', ['--dry-run' => true])
            ->expectsOutputToContain('0 unused upload(s)')
            ->assertSuccessful();
        $this->artisan('esign:contracts:prune-uploads')->expectsOutputToContain('Removed 0 unused upload(s)')->assertSuccessful();

        foreach ([$fresh, $expired] as $kept) {
            $this->assertNotNull(ContractImportUpload::query()->find($kept->getKey()));
            $this->assertTrue(Storage::disk('documents')->exists((string) $kept->path));
        }

        // The grace period is configurable: with none, both go.
        config(['esign.contracts.unused_upload_grace_days' => 0]);
        $this->artisan('esign:contracts:prune-uploads', ['--dry-run' => true])
            ->expectsOutputToContain('2 unused upload(s)')
            ->assertSuccessful();
        $this->assertSame(2, ContractImportUpload::query()->count(), 'A dry run removes nothing.');
        $this->assertSame(2, app(UnusedUploadPruner::class)->prune()['uploads_removed']);
    }

    public function test_an_upload_that_was_imported_is_kept_with_its_file(): void
    {
        $pdf = ImportScenario::pdf('imported from an upload');
        $upload = $this->upload($pdf);

        $this->postJson('/api/v1/contracts/import', ['document_id' => $upload->public_id] + array_diff_key(
            ImportScenario::body('FROM-UPLOAD', ['contract_reference' => 'FROM-UPLOAD']),
            ['document' => true],
        ), $this->headers())->assertCreated();

        $this->travel(60)->days();
        $result = app(UnusedUploadPruner::class)->prune();

        $this->assertSame(0, $result['uploads_removed']);
        $this->assertNotNull(ContractImportUpload::query()->find($upload->getKey())?->consumed_at);
        $record = ImportedRecord::query()->where('source_id', 'FROM-UPLOAD')->sole();
        $this->assertSame($upload->path, $record->path);
        $this->assertSame($pdf, Storage::disk('documents')->get($record->path));
    }

    public function test_a_file_an_imported_document_or_a_waiting_upload_also_names_is_kept(): void
    {
        // The same bytes, imported inline: one content-addressed object for both.
        $shared = ImportScenario::pdf('also imported inline');
        $this->postJson('/api/v1/contracts/import', ImportScenario::body('INLINE', ['contract_reference' => 'INLINE'], $shared), $this->headers())
            ->assertCreated();
        $withRecord = $this->upload($shared);

        $waitedFor = ImportScenario::pdf('a later upload of the same file');
        $abandoned = $this->upload($waitedFor);
        $this->travel(24 + 7 * 24 + 1)->hours();
        $waiting = $this->upload($waitedFor);
        $this->assertSame($abandoned->path, $waiting->path);

        $result = app(UnusedUploadPruner::class)->prune();

        $this->assertSame(['uploads_removed' => 2, 'objects_removed' => 0, 'objects_kept' => 2, 'skipped' => 0, 'failed' => 0], $result);
        $this->assertNull(ContractImportUpload::query()->find($withRecord->getKey()));
        $this->assertNull(ContractImportUpload::query()->find($abandoned->getKey()));
        $this->assertSame($shared, Storage::disk('documents')->get((string) $withRecord->path));
        $this->assertSame($waitedFor, Storage::disk('documents')->get((string) $waiting->path));

        // The waiting upload is still good for its import.
        $this->postJson('/api/v1/contracts/import', ['document_id' => $waiting->public_id] + array_diff_key(
            ImportScenario::body('WAITED', ['contract_reference' => 'WAITED']),
            ['document' => true],
        ), $this->headers())->assertCreated();
    }

    public function test_an_upload_that_never_received_its_file_is_removed(): void
    {
        $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'never-sent.pdf', 'file_size' => 100], $this->headers())
            ->assertCreated();
        $this->travel(9)->days();

        $result = app(UnusedUploadPruner::class)->prune();

        $this->assertSame(['uploads_removed' => 1, 'objects_removed' => 0, 'objects_kept' => 0, 'skipped' => 0, 'failed' => 0], $result);
        $this->assertFalse(ContractImportUpload::query()->where('public_id', $issued->json('document_id'))->exists());
    }

    public function test_an_upload_claimed_after_it_was_selected_is_not_removed(): void
    {
        $upload = $this->upload(ImportScenario::pdf('claimed in between'));
        $this->travel(9)->days();

        // Stand in for an import that claims the upload between the selection and the decision:
        // the moment the candidates have been listed, the row is marked used. The grammar quotes
        // identifiers with double quotes on SQLite and with backticks on MySQL and MariaDB.
        $claimed = false;
        DB::listen(static function (QueryExecuted $query) use ($upload, &$claimed): void {
            if ($claimed || preg_match('/^select ["`]id["`] from ["`]contract_import_uploads["`]/i', $query->sql) !== 1) {
                return;
            }

            $claimed = true;
            DB::table('contract_import_uploads')->where('id', $upload->getKey())->update(['consumed_at' => CarbonImmutable::now()]);
        });

        $result = app(UnusedUploadPruner::class)->prune();

        $this->assertTrue($claimed);
        $this->assertSame(['uploads_removed' => 0, 'objects_removed' => 0, 'objects_kept' => 0, 'skipped' => 1, 'failed' => 0], $result);
        $this->assertNotNull(ContractImportUpload::query()->find($upload->getKey()));
        $this->assertTrue(Storage::disk('documents')->exists((string) $upload->path));
    }

    public function test_a_file_that_cannot_be_deleted_keeps_its_row_for_the_next_run(): void
    {
        $upload = $this->upload(ImportScenario::pdf('storage refuses'));
        $this->travel(9)->days();

        $real = app(ArtifactStore::class);
        $this->app->instance(ArtifactStore::class, $this->storeWith($real, onDelete: static function (): void {
            throw new ArtifactStorageException('Synthetic storage outage.');
        }));

        $this->artisan('esign:contracts:prune-uploads')->expectsOutputToContain('1 could not be removed')->assertFailed();

        $this->assertNotNull(ContractImportUpload::query()->find($upload->getKey()), 'The row still names the file, for the next run.');
        $this->assertTrue(Storage::disk('documents')->exists((string) $upload->path));

        $this->app->instance(ArtifactStore::class, $real);
        $this->assertSame(1, app(UnusedUploadPruner::class)->prune()['objects_removed']);
        $this->assertFalse(Storage::disk('documents')->exists((string) $upload->path));
    }

    public function test_a_file_a_new_upload_reuses_while_it_is_being_removed_is_put_back(): void
    {
        $pdf = ImportScenario::pdf('sent again as it was being removed');
        $abandoned = $this->upload($pdf);
        $this->travel(9)->days();

        // The pruner runs at the worst moment for a new PUT of the same bytes: store() has found
        // the object under their key and checked it, but the new row does not name it yet, so
        // nothing tells the pruner the object is about to be needed again.
        $pruner = app(UnusedUploadPruner::class);
        $real = app(ArtifactStore::class);
        $pruned = null;
        $this->app->instance(ArtifactStore::class, $this->storeWith(
            $real,
            afterDigest: static function (string $path) use ($abandoned, $pruner, &$pruned): void {
                if ($pruned === null && $path === $abandoned->path) {
                    $pruned = $pruner->prune();
                }
            },
        ));

        // Called directly: the route keeps the controller, and the store in it, from the first PUT.
        $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'again.pdf', 'file_size' => strlen($pdf)], $this->headers())
            ->assertCreated();
        $fresh = app(ImportedDocuments::class)->receive((string) $issued->json('document_id'), self::stream($pdf), 'application/pdf');

        $this->assertSame(['uploads_removed' => 1, 'objects_removed' => 1, 'objects_kept' => 0, 'skipped' => 0, 'failed' => 0], $pruned);
        $this->assertSame($abandoned->path, $fresh->path);
        $this->assertSame($pdf, Storage::disk('documents')->get((string) $fresh->path), 'The PUT that succeeded left its bytes in storage.');

        $this->postJson('/api/v1/contracts/import', ['document_id' => $fresh->public_id] + array_diff_key(
            ImportScenario::body('SENT-AGAIN', ['contract_reference' => 'SENT-AGAIN']),
            ['document' => true],
        ), $this->headers())->assertCreated();
    }

    public function test_an_upload_whose_file_cannot_be_put_back_can_be_sent_again(): void
    {
        $pdf = ImportScenario::pdf('put back fails');
        $abandoned = $this->upload($pdf);
        $this->travel(9)->days();

        $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'again.pdf', 'file_size' => strlen($pdf)], $this->headers())
            ->assertCreated();

        // As above, and then storage refuses the write that would put the bytes back.
        $pruner = app(UnusedUploadPruner::class);
        $real = app(ArtifactStore::class);
        $pruned = false;
        $this->app->instance(ArtifactStore::class, $this->storeWith(
            $real,
            afterDigest: static function (string $path) use ($abandoned, $pruner, &$pruned): void {
                if (! $pruned && $path === $abandoned->path) {
                    $pruned = true;
                    $pruner->prune();
                }
            },
            onPut: static function (): void {
                throw new ArtifactStorageException('Synthetic storage outage.');
            },
        ));

        try {
            app(ImportedDocuments::class)->receive((string) $issued->json('document_id'), self::stream($pdf), 'application/pdf');
            $this->fail('A PUT whose bytes are not in storage was reported as received.');
        } catch (ArtifactStorageException) {
            // Expected.
        }

        $this->assertTrue($pruned);
        $upload = ContractImportUpload::query()->where('public_id', $issued->json('document_id'))->sole();
        $this->assertNull($upload->uploaded_at, 'The claim is released, so the same URL can be retried.');
        $this->assertFalse($upload->hasBytes());

        $this->app->instance(ArtifactStore::class, $real);
        app(ImportedDocuments::class)->receive((string) $issued->json('document_id'), self::stream($pdf), 'application/pdf');
        $this->assertSame($pdf, Storage::disk('documents')->get((string) $upload->refresh()->path));
    }

    public function test_it_skips_in_a_restore_drill(): void
    {
        $upload = $this->upload(ImportScenario::pdf('restored copy'));
        $this->travel(9)->days();
        config(['esign.restore_drill' => true]);

        $this->artisan('esign:contracts:prune-uploads')->expectsOutputToContain('Restore drill')->assertSuccessful();

        $this->assertNotNull(ContractImportUpload::query()->find($upload->getKey()));
    }

    public function test_it_is_scheduled_daily_without_overlapping(): void
    {
        $events = array_values(array_filter(
            app(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'esign:contracts:prune-uploads'),
        ));

        $this->assertCount(1, $events);
        $this->assertSame('40 4 * * *', $events[0]->expression);
        $this->assertTrue($events[0]->withoutOverlapping);
    }

    private function upload(string $pdf): ContractImportUpload
    {
        $issued = $this->postJson('/api/v1/contracts/import/uploads', ['file_name' => 'synthetic.pdf', 'file_size' => strlen($pdf)], $this->headers())
            ->assertCreated();
        $this->call('PUT', (string) $issued->json('upload_url'), [], [], [], ['CONTENT_TYPE' => 'application/pdf'], $pdf)->assertOk();

        return ContractImportUpload::query()->where('public_id', $issued->json('document_id'))->sole();
    }

    /**
     * The real store, with a hook after each digest read and a replacement for writes and
     * deletes where one is given.
     *
     * @param  (Closure(string): void)|null  $afterDigest  Called with the path just read.
     */
    private function storeWith(ArtifactStore $inner, ?Closure $afterDigest = null, ?Closure $onPut = null, ?Closure $onDelete = null): ArtifactStore
    {
        return new class($inner, $afterDigest, $onPut, $onDelete) implements ArtifactStore
        {
            public function __construct(
                private readonly ArtifactStore $inner,
                private readonly ?Closure $afterDigest,
                private readonly ?Closure $onPut,
                private readonly ?Closure $onDelete,
            ) {}

            public function putVerified(string $disk, ArtifactStorageKey $key, string $bytes, string $sha256): void
            {
                if ($this->onPut !== null) {
                    ($this->onPut)();

                    return;
                }

                $this->inner->putVerified($disk, $key, $bytes, $sha256);
            }

            public function move(string $disk, string $from, string $to): void
            {
                $this->inner->move($disk, $from, $to);
            }

            public function digestOf(string $disk, string $path): string
            {
                $digest = $this->inner->digestOf($disk, $path);

                if ($this->afterDigest !== null) {
                    ($this->afterDigest)($path);
                }

                return $digest;
            }

            public function exists(string $disk, string $path): bool
            {
                return $this->inner->exists($disk, $path);
            }

            public function get(string $disk, string $path): string
            {
                return $this->inner->get($disk, $path);
            }

            public function readStream(string $disk, string $path)
            {
                return $this->inner->readStream($disk, $path);
            }

            public function listWithTimestamps(string $disk, string $prefix): array
            {
                return $this->inner->listWithTimestamps($disk, $prefix);
            }

            public function delete(string $disk, string $path): void
            {
                if ($this->onDelete !== null) {
                    ($this->onDelete)();

                    return;
                }

                $this->inner->delete($disk, $path);
            }
        };
    }

    /** @return resource */
    private static function stream(string $bytes)
    {
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return NativeApiScenario::headers($this->scenario->credential([Scope::ContractsWrite]));
    }
}

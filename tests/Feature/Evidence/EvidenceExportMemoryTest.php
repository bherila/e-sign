<?php

declare(strict_types=1);

namespace Tests\Feature\Evidence;

use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactKind;
use App\Domain\Evidence\Finalization\EvidenceExporter;
use App\Domain\Evidence\Finalization\Exceptions\FinalizationException;
use App\Domain\Evidence\Finalization\ExportStaging;
use App\Domain\Preparation\Documents\Models\DocumentRevision;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FinalizationScenario;
use Tests\Support\UsesPrivateExportDirectory;
use Tests\TestCase;
use ZipArchive;

/**
 * The evidence export never holds its members in memory at once.
 *
 * An export at the configured ceilings is several hundred megabytes of mostly incompressible
 * PDF (originals, reviewed revisions, one executed PDF per set member and the combined one),
 * which is more than the shipped 512 MB `memory_limit`. Each member is therefore streamed into
 * a private staging file and hashed on the way, and the archive is built from the files. These
 * tests pin the three properties that design promises: the archive's contents are exactly the
 * stored bytes, peak memory does not grow with the size of the members, and nothing staged is
 * left behind on any path out.
 */
class EvidenceExportMemoryTest extends TestCase
{
    use RefreshDatabase;
    use UsesPrivateExportDirectory;

    /** Several multi-megabyte, incompressible members: the shape of an image-heavy set. */
    private const LARGE_MEMBERS = 6;

    private const LARGE_MEMBER_BYTES = 8 * 1024 * 1024;

    public function test_every_archived_member_is_byte_identical_to_its_stored_object(): void
    {
        $scenario = $this->finalized();
        $envelope = $scenario->envelope->refresh();

        $expected = [];

        foreach (Artifact::query()->where('envelope_id', $envelope->getKey())->get() as $artifact) {
            $expected[$this->memberName($artifact)] = $artifact->sha256;
        }

        $review = DocumentRevision::query()->findOrFail($envelope->document_revision_id);
        $expected['reviewed-revision.pdf'] = $review->sha256;

        $path = app(EvidenceExporter::class)->bundle($envelope);

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path) === true);

            $manifest = json_decode((string) $zip->getFromName(EvidenceExporter::MANIFEST), true, 32, JSON_THROW_ON_ERROR);
            $listed = array_column($manifest['files'], null, 'file');

            foreach ($expected as $name => $sha256) {
                $bytes = $zip->getFromName($name);

                $this->assertIsString($bytes, $name.' is missing from the archive.');
                $this->assertSame($sha256, hash('sha256', $bytes), $name.' differs from the stored object.');
                $this->assertSame($sha256, $listed[$name]['sha256']);
                $this->assertSame(strlen($bytes), $listed[$name]['bytes']);
            }

            // The generated members are staged from strings and still listed exactly.
            foreach (['seal-certificate.pem', 'validation-report.json'] as $name) {
                $bytes = (string) $zip->getFromName($name);
                $this->assertSame(hash('sha256', $bytes), $listed[$name]['sha256']);
                $this->assertSame(strlen($bytes), $listed[$name]['bytes']);
            }

            $zip->close();
        } finally {
            @unlink($path);
        }
    }

    public function test_peak_memory_does_not_grow_with_the_size_of_the_members(): void
    {
        $scenario = $this->finalized();
        $envelope = $scenario->envelope->refresh();
        $digests = $this->addLargeMembers($envelope->getKey());
        $total = self::LARGE_MEMBERS * self::LARGE_MEMBER_BYTES;

        $stagingBefore = $this->stagingDirectories();

        gc_collect_cycles();
        memory_reset_peak_usage();
        $baseline = memory_get_usage();

        $path = app(EvidenceExporter::class)->bundle($envelope);

        $growth = memory_get_peak_usage() - $baseline;

        try {
            // Holding the members would cost at least their sum (48 MiB here). Streaming costs a
            // few 512 KB chunks plus the manifest, whatever the members weigh.
            $this->assertLessThan(
                intdiv($total, 8),
                $growth,
                'Exporting '.$total.' bytes of members raised peak memory by '.$growth.' bytes.',
            );

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path) === true);

            foreach ($digests as $slot => $sha256) {
                $stream = $zip->getStream('executed-document-'.$slot.'.pdf');
                $this->assertIsResource($stream);

                $context = hash_init('sha256');
                hash_update_stream($context, $stream);
                fclose($stream);

                $this->assertSame($sha256, hash_final($context));
            }

            $zip->close();
        } finally {
            @unlink($path);
        }

        $this->assertSame([], array_values(array_diff($this->stagingDirectories(), $stagingBefore)));
    }

    public function test_a_member_that_does_not_match_its_record_is_refused_and_nothing_is_left_behind(): void
    {
        $scenario = $this->finalized();
        $envelope = $scenario->envelope->refresh();

        Storage::disk('documents')->put('exports-test/tampered.pdf', 'not the bytes the record names');

        Artifact::query()->create([
            'envelope_id' => $envelope->getKey(),
            'kind' => ArtifactKind::ExecutedDocument,
            'slot' => 1,
            'disk' => 'documents',
            'path' => 'exports-test/tampered.pdf',
            'sha256' => str_repeat('0', 64),
            'bytes' => 30,
            'generation' => 1,
            'published_at' => CarbonImmutable::now(),
        ]);

        $stagingBefore = $this->stagingDirectories();
        $archivesBefore = glob(ExportStaging::workingDirectory().'/esign-evidence-*') ?: [];

        try {
            app(EvidenceExporter::class)->bundle($envelope);
            $this->fail('A member that does not hash to its recorded digest was exported.');
        } catch (FinalizationException $exception) {
            $this->assertStringContainsString('does not hash to the digest its record names', $exception->getMessage());
        }

        $this->assertSame([], array_values(array_diff($this->stagingDirectories(), $stagingBefore)));
        $this->assertSame(
            [],
            array_values(array_diff(glob(ExportStaging::workingDirectory().'/esign-evidence-*') ?: [], $archivesBefore)),
        );
    }

    public function test_an_export_stages_and_builds_its_archive_in_the_configured_working_directory(): void
    {
        $scenario = $this->finalized();
        $envelope = $scenario->envelope->refresh();
        $directory = ExportStaging::workingDirectory();

        $this->assertNotSame(rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR), $directory);

        $staging = ExportStaging::create();

        try {
            $this->assertSame($directory, dirname($staging->directory()));
        } finally {
            $staging->cleanUp();
        }

        $path = app(EvidenceExporter::class)->bundle($envelope);

        try {
            $this->assertSame($directory, dirname($path));
        } finally {
            @unlink($path);
        }
    }

    public function test_staged_files_are_private_and_removed_on_clean_up(): void
    {
        $staging = ExportStaging::create();

        try {
            $fromString = $staging->fromString('certificate');

            $source = fopen('php://memory', 'w+b');
            $this->assertIsResource($source);
            fwrite($source, str_repeat('x', ExportStaging::CHUNK_BYTES * 2 + 7));
            rewind($source);

            $fromStream = $staging->fromStream($source);

            $this->assertSame(0700, fileperms($staging->directory()) & 0777);
            $this->assertSame(0600, fileperms($fromString->path) & 0777);
            $this->assertSame(0600, fileperms($fromStream->path) & 0777);

            $this->assertSame(hash('sha256', 'certificate'), $fromString->sha256);
            $this->assertSame(11, $fromString->bytes);
            $this->assertSame(hash('sha256', str_repeat('x', ExportStaging::CHUNK_BYTES * 2 + 7)), $fromStream->sha256);
            $this->assertSame(ExportStaging::CHUNK_BYTES * 2 + 7, $fromStream->bytes);
            $this->assertSame(hash_file('sha256', $fromStream->path), $fromStream->sha256);
            $this->assertFalse(is_resource($source), 'The source stream is closed once staged.');
        } finally {
            $staging->cleanUp();
        }

        $this->assertDirectoryDoesNotExist($staging->directory());
    }

    // ---------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------

    private function finalized(): FinalizationScenario
    {
        $scenario = FinalizationScenario::signed();
        $scenario->finalizer()->finalize($scenario->envelope);

        return $scenario;
    }

    /**
     * Published `executed_document` artifacts of incompressible bytes, as a large set would have.
     *
     * @return array<int, string> Slot => SHA-256.
     */
    private function addLargeMembers(int $envelopeId): array
    {
        $digests = [];

        for ($slot = 1; $slot <= self::LARGE_MEMBERS; $slot++) {
            $bytes = random_bytes(self::LARGE_MEMBER_BYTES);
            $sha256 = hash('sha256', $bytes);
            $path = 'exports-test/'.$sha256.'.pdf';

            Storage::disk('documents')->put($path, $bytes);
            unset($bytes);

            Artifact::query()->create([
                'envelope_id' => $envelopeId,
                'kind' => ArtifactKind::ExecutedDocument,
                'slot' => $slot,
                'disk' => 'documents',
                'path' => $path,
                'sha256' => $sha256,
                'bytes' => self::LARGE_MEMBER_BYTES,
                'generation' => 1,
                'published_at' => CarbonImmutable::now(),
            ]);

            $digests[$slot] = $sha256;
        }

        return $digests;
    }

    private function memberName(Artifact $artifact): string
    {
        return match ($artifact->kind) {
            ArtifactKind::ExecutedPdf => 'executed-agreement.pdf',
            ArtifactKind::CompletionReport => 'completion-report.pdf',
            ArtifactKind::EvidenceJson => 'evidence.json',
            ArtifactKind::ExecutedDocument => 'executed-document-'.$artifact->slot.'.pdf',
        };
    }

    /** @return list<string> */
    private function stagingDirectories(): array
    {
        return glob(ExportStaging::workingDirectory().'/esign-export-*', GLOB_ONLYDIR) ?: [];
    }
}

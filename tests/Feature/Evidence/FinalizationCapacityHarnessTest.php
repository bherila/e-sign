<?php

declare(strict_types=1);

namespace Tests\Feature\Evidence;

use App\Domain\Evidence\Contracts\PdfSealer;
use App\Domain\Evidence\Sealing\AssuranceLevel;
use App\Domain\Evidence\Sealing\SealedArtifact;
use App\Domain\Evidence\Sealing\SealRequest;
use App\Domain\Preparation\TcPdf\TcPdfPreflight;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\Capacity\CapacityWorkload;
use Tests\Support\Capacity\FinalizationCapacityHarness;
use Tests\Support\Capacity\SyntheticCapacityPdf;
use Tests\TestCase;

/**
 * The finalization capacity harness itself, at sizes small enough for every CI run (issue #280).
 *
 * The full-size measurements are not part of the suite: they generate and seal hundreds of
 * megabytes and run from `scripts/finalization-capacity.php` (docs/operations/capacity.md). What
 * is pinned here is that the harness still measures what it claims to: the generator is
 * deterministic and honest about size and pages, a generated set goes through real admission and
 * real finalization with every stage recorded, a refusal at admission is reported rather than
 * thrown, and the documented command runs end to end.
 */
class FinalizationCapacityHarnessTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_generator_is_deterministic_and_lands_just_under_its_target(): void
    {
        $preflight = new TcPdfPreflight;

        foreach ([SyntheticCapacityPdf::VARIANT_IMAGE, SyntheticCapacityPdf::VARIANT_TEXT] as $variant) {
            $target = 400_000;
            $bytes = SyntheticCapacityPdf::build('determinism', 4, $target, $variant);

            $this->assertSame($bytes, SyntheticCapacityPdf::build('determinism', 4, $target, $variant), $variant.' is reproducible');
            $this->assertNotSame($bytes, SyntheticCapacityPdf::build('another seed', 4, $target, $variant), $variant.' depends on its seed');
            $this->assertLessThanOrEqual($target, strlen($bytes));
            $this->assertGreaterThan(0.9 * $target, strlen($bytes), $variant.' reaches its size with content, not by falling short');

            $report = $preflight->inspect($bytes);
            $this->assertTrue($report->isAccepted(), $variant.' passes preflight');
            $this->assertSame(4, $report->metrics->pageCount);
        }
    }

    public function test_every_named_workload_parses_and_an_unknown_one_is_refused(): void
    {
        foreach (array_keys(CapacityWorkload::NAMED) as $name) {
            $this->assertGreaterThan(0, CapacityWorkload::parse($name)->count(), $name);
        }

        $count = CapacityWorkload::parse('count-image');
        $this->assertSame(20, $count->count());
        $this->assertSame(5 * 1024 * 1024, $count->documents[0]['bytes']);

        $this->expectException(InvalidArgumentException::class);
        CapacityWorkload::parse('20 documents please');
    }

    public function test_a_small_set_is_admitted_finalized_verified_and_measured_stage_by_stage(): void
    {
        $result = (new FinalizationCapacityHarness(CapacityWorkload::parse('2x3x0.25-image')))->run();

        $this->assertTrue($result['admission']['accepted']);
        $this->assertSame(['documents' => 2, 'bytes' => $result['set']['bytes'], 'pages' => 6], $result['set']);

        // Admitted through real intake, byte for byte: the review revision is the generated file.
        foreach ($result['documents'] as $document) {
            $this->assertSame($document['generated_sha256'], $document['sha256']);
            $this->assertSame(3, $document['pages']);
        }

        // The combined document and one per member; each of the three sealed, and read back by the
        // finalizer and by the sealer itself; five objects stored.
        $stages = $result['finalize']['stages'];
        $this->assertSame(3, $stages['assemble']['calls']);
        $this->assertSame(3, $stages['seal']['calls']);
        $this->assertSame(6, $stages['validate']['calls']);
        $this->assertSame(5, $stages['store']['calls']);
        $this->assertSame(1, $stages['finalize']['calls']);

        foreach ($stages as $name => $stage) {
            $this->assertGreaterThan(0, $stage['peak_allocated'], $name);
            $this->assertGreaterThanOrEqual($stage['peak_allocated'], $stages['finalize']['peak_allocated'], 'finalize contains '.$name);
        }

        $verification = $result['verification'];
        $this->assertSame('completed', $verification['envelope_state']);
        $this->assertSame(1, $verification['completion_events']);
        $this->assertSame(
            ['completion_report:0', 'evidence_json:0', 'executed_document:1', 'executed_document:2', 'executed_pdf:0'],
            array_map(static fn (array $a): string => $a['kind'].':'.$a['slot'], $verification['artifacts']),
        );
        $this->assertGreaterThan(0, $result['export']['bytes']);
    }

    public function test_a_single_text_document_is_finalized_with_the_text_variant(): void
    {
        $result = (new FinalizationCapacityHarness(CapacityWorkload::parse('1x2x0.1-text')))->run(export: false);

        $this->assertSame('completed', $result['verification']['envelope_state']);
        $this->assertSame(3, count($result['verification']['artifacts']));
        $this->assertArrayNotHasKey('export', $result);
    }

    public function test_the_phase_file_is_replaced_whole_so_the_runner_never_reads_it_half_written(): void
    {
        $file = sys_get_temp_dir().'/esign-capacity-phase-'.bin2hex(random_bytes(6));
        file_put_contents($file, 'before');
        $reader = fopen($file, 'r');

        try {
            (new FinalizationCapacityHarness(CapacityWorkload::parse('1x1x0.05-image'), phaseFile: $file))->run(export: false);

            // Written in place, the file already open here would have been emptied and refilled.
            $this->assertSame('before', stream_get_contents($reader));
            $this->assertStringStartsWith("done\n", (string) file_get_contents($file));
        } finally {
            fclose($reader);
            File::delete([$file, $file.'.next']);
        }
    }

    public function test_a_document_admission_refuses_is_reported_as_a_refusal(): void
    {
        config(['esign.documents.max_bytes' => 100_000]);

        $result = (new FinalizationCapacityHarness(CapacityWorkload::parse('1x2x0.25-image')))->run();

        $this->assertFalse($result['admission']['accepted']);
        $this->assertStringContainsString('Intake refused document 1', $result['admission']['reason']);
        $this->assertFalse($result['documents'][0]['admitted']);
        $this->assertArrayNotHasKey('finalize', $result);
    }

    public function test_a_finalization_that_fails_is_reported_with_the_state_it_left(): void
    {
        $this->app->extend(PdfSealer::class, static fn (PdfSealer $sealer): PdfSealer => new class($sealer) implements PdfSealer
        {
            public function __construct(private readonly PdfSealer $inner) {}

            public function seal(SealRequest $request): SealedArtifact
            {
                throw new RuntimeException('Synthetic sealing failure.');
            }

            public function preflight(AssuranceLevel $level): void
            {
                $this->inner->preflight($level);
            }
        });

        $result = (new FinalizationCapacityHarness(CapacityWorkload::parse('1x2x0.1-image')))->run();

        $this->assertTrue($result['admission']['accepted']);
        $this->assertSame('finalization_failed', $result['failure']['envelope_state']);
        $this->assertStringContainsString('Synthetic sealing failure.', $result['failure']['error']);
        $this->assertSame(1, $result['finalize']['stages']['seal']['calls']);
        $this->assertArrayNotHasKey('verification', $result);
        $this->assertArrayNotHasKey('export', $result);
    }

    public function test_the_documented_command_runs_a_workload_in_a_fresh_process_and_reports_it(): void
    {
        $out = sys_get_temp_dir().'/esign-capacity-smoke-'.bin2hex(random_bytes(6));

        try {
            $process = new Process(
                [PHP_BINARY, base_path('scripts/finalization-capacity.php'), '--workload=1x1x0.05-image', '--profile=cpanel-in-process', '--no-export', '--out='.$out],
                base_path(),
            );
            $process->setTimeout(120)->run();

            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());

            $report = json_decode((string) file_get_contents($out.'/results.json'), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(PHP_VERSION, $report['machine']['php_version']);

            [$row] = $report['summary'];
            $this->assertSame('completed', $row['outcome']);
            $this->assertTrue($row['within_hard_limits']);
            $this->assertGreaterThan(0, $row['php_peak_allocated_bytes']);
            $this->assertSame(1024 ** 3, $row['memory_limit_bytes']);
            $this->assertStringContainsString('| 1x1x0.05-image | cpanel-in-process | completed |', $process->getOutput());
            $this->assertFileExists($out.'/results.csv');
        } finally {
            File::deleteDirectory($out);
        }
    }

    public function test_the_job_timeout_applies_to_each_job_of_a_repeated_run_not_to_the_batch(): void
    {
        // Six jobs of about 1.2 seconds against a 5-second job timeout: each fits, the batch does
        // not. A deadline measured from the first job would kill the fifth as a timeout. The gaps
        // are wide on purpose: on a busy CI runner a job has taken over a second more than its pause.
        $out = sys_get_temp_dir().'/esign-capacity-smoke-'.bin2hex(random_bytes(6));

        try {
            $process = new Process(
                [PHP_BINARY, base_path('scripts/finalization-capacity.php'), '--workload=1x1x0.05-image', '--profile=cpanel-in-process', '--repeat=6', '--no-export', '--job-timeout=5', '--out='.$out],
                base_path(),
                ['ESIGN_CAPACITY_JOB_PAUSE_SECONDS' => '1.2'],
            );
            $process->setTimeout(120)->run();

            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());

            $report = json_decode((string) file_get_contents($out.'/results.json'), true, 512, JSON_THROW_ON_ERROR);
            [$run] = $report['runs'];
            $this->assertSame('completed', $run['outcome']);
            $this->assertCount(6, $run['repeat']);
            $this->assertSame(5, $run['limits']['job_timeout_seconds']);

            // The batch is still measured as a whole, over the timeout, and each job on its own,
            // under it. The runner times a job from outside, by reading the phase file every 100 ms
            // or later on a busy machine, so a job can measure less than its pause: half of it is
            // enough to show that the job was timed.
            $this->assertGreaterThan(5.0, $run['phases']['finalize']['seconds']);
            $this->assertCount(6, $run['jobs']);
            foreach ($run['jobs'] as $job) {
                $this->assertGreaterThan(0.6, $job['seconds']);
                $this->assertLessThan(5.0, $job['seconds']);
            }
        } finally {
            File::deleteDirectory($out);
        }
    }

    public function test_a_job_that_overruns_the_job_timeout_is_reported_as_a_timeout(): void
    {
        $out = sys_get_temp_dir().'/esign-capacity-smoke-'.bin2hex(random_bytes(6));

        try {
            $process = new Process(
                [PHP_BINARY, base_path('scripts/finalization-capacity.php'), '--workload=1x1x0.05-image', '--profile=cpanel-in-process', '--repeat=2', '--no-export', '--job-timeout=1', '--out='.$out],
                base_path(),
                ['ESIGN_CAPACITY_JOB_PAUSE_SECONDS' => '3'],
            );
            $process->setTimeout(120)->run();

            $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());

            $report = json_decode((string) file_get_contents($out.'/results.json'), true, 512, JSON_THROW_ON_ERROR);
            [$run] = $report['runs'];
            $this->assertSame('timeout', $run['outcome']);
            $this->assertCount(1, $run['jobs'], 'The first job is stopped; the second never starts.');
            $this->assertFalse($report['summary'][0]['within_hard_limits']);
        } finally {
            File::deleteDirectory($out);
        }
    }
}

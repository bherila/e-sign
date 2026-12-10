<?php

declare(strict_types=1);

namespace Tests\Capacity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Capacity\CapacityWorkload;
use Tests\Support\Capacity\FinalizationCapacityHarness;
use Tests\TestCase;

/**
 * One finalization capacity measurement (issue #280), driven by `scripts/finalization-capacity.php`.
 *
 * Deliberately outside every testsuite in `phpunit.xml`: a workload at the ceilings generates
 * and seals hundreds of megabytes, which does not belong in `composer test`. The runner starts
 * one fresh PHP process per workload and profile, under that profile's `memory_limit`, and
 * names the workload in the environment:
 *
 * | Variable | Meaning |
 * |---|---|
 * | `ESIGN_CAPACITY_WORKLOAD` | a name from `CapacityWorkload::NAMED`, or `<n>x<pages>x<MiB>-<image\|text>` |
 * | `ESIGN_CAPACITY_ISOLATION` | `process`, `in_process` or `auto` (docs/adr/0006) |
 * | `ESIGN_CAPACITY_REPEAT` | envelopes finalized one after another in this process (default 1) |
 * | `ESIGN_CAPACITY_EXPORT` | `0` to skip the evidence export after finalization |
 * | `ESIGN_CAPACITY_RESULT` | where the JSON result is written |
 * | `ESIGN_CAPACITY_PHASE_FILE` | where the current phase is written, for the runner's sampling |
 * | `ESIGN_CAPACITY_JOB_PAUSE_SECONDS` | added to each job, inside its measured window; for the runner's own tests |
 *
 * Without `ESIGN_CAPACITY_WORKLOAD` it skips. The small, always-on regression for the harness
 * itself is tests/Feature/Evidence/FinalizationCapacityHarnessTest.php.
 */
class FinalizationCapacityTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_capacity_workload_finalizes_or_is_refused_at_admission(): void
    {
        $workload = (string) getenv('ESIGN_CAPACITY_WORKLOAD');

        if ($workload === '') {
            $this->markTestSkipped('Set ESIGN_CAPACITY_WORKLOAD, or run scripts/finalization-capacity.php.');
        }

        $harness = new FinalizationCapacityHarness(
            CapacityWorkload::parse($workload),
            isolation: (string) (getenv('ESIGN_CAPACITY_ISOLATION') ?: 'process'),
            phaseFile: getenv('ESIGN_CAPACITY_PHASE_FILE') ?: null,
            jobPauseSeconds: (float) (getenv('ESIGN_CAPACITY_JOB_PAUSE_SECONDS') ?: 0),
        );

        $result = $harness->run(
            repeat: max(1, (int) (getenv('ESIGN_CAPACITY_REPEAT') ?: 1)),
            export: getenv('ESIGN_CAPACITY_EXPORT') !== '0',
        );
        $path = getenv('ESIGN_CAPACITY_RESULT');

        if (is_string($path) && $path !== '') {
            file_put_contents($path, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }

        // A refusal is a measured outcome; a run that was admitted has already been verified by
        // the harness, which throws on any incomplete or unreadable publication.
        $this->assertArrayHasKey('admission', $result);

        // A finalization that failed is a measured outcome too, recorded above with the state it
        // left the envelope in; it still fails the case, so the runner reports it.
        if (isset($result['failure'])) {
            $this->fail('Finalization failed: '.$result['failure']['error']);
        }

        if ($result['admission']['accepted'] === true) {
            $this->assertSame('completed', $result['verification']['envelope_state']);
        }
    }
}

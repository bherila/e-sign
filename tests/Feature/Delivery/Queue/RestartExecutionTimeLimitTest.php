<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery\Queue;

use App\Domain\Delivery\Queue\RestartExecutionTimeLimit;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * `max_execution_time` is per job in a queue worker, not per worker (issue #280,
 * docs/operations/capacity.md).
 *
 * PHP counts the limit once per process, and a worker is one process for its whole life: the
 * shipped image's 300 seconds would otherwise be shared by every job the worker runs in its hour,
 * and the job that crossed it would die whatever its own size. Only a real process can show that,
 * so the fixture runs jobs through the queue in a child with a limit shorter than their total and
 * longer than any one of them.
 */
class RestartExecutionTimeLimitTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../../../Fixtures/queue/cpu-bound-jobs.php';

    public function test_the_listener_is_registered_for_console_processes(): void
    {
        $this->assertTrue(Event::hasListeners(JobProcessing::class));
        $this->assertContains(
            RestartExecutionTimeLimit::class,
            array_map(
                static fn ($listener): string => is_string($listener) ? $listener : '',
                $this->app['events']->getRawListeners()[JobProcessing::class] ?? [],
            ),
        );
    }

    public function test_jobs_that_together_exceed_the_limit_each_get_all_of_it(): void
    {
        // Three jobs of 0.6 CPU seconds against a one-second limit: 1.8 seconds in all, which the
        // limit counted once per process would stop during the second job.
        $process = new Process([PHP_BINARY, '-d', 'max_execution_time=1', self::FIXTURE, '3', '0.6']);
        $process->setTimeout(60);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('job 3 finished', $process->getOutput());
        $this->assertStringNotContainsString('Maximum execution time', $process->getOutput().$process->getErrorOutput());
    }

    public function test_jobs_still_run_on_a_host_that_disables_set_time_limit(): void
    {
        // Shared hosts can list set_time_limit in disable_functions while keeping a positive
        // max_execution_time. The jobs then run under the host's limit as it stands, rather than
        // every job failing before it starts.
        $process = new Process([
            PHP_BINARY, '-d', 'max_execution_time=30', '-d', 'disable_functions=set_time_limit',
            self::FIXTURE, '2', '0.05',
        ]);
        $process->setTimeout(60);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('job 2 finished', $process->getOutput());
    }
}

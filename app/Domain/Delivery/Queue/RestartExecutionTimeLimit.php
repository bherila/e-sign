<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Queue;

use Illuminate\Queue\Events\JobProcessing;

/**
 * Gives every queued job the whole of `max_execution_time`, rather than what earlier jobs left.
 *
 * A worker is one CLI process, and PHP counts `max_execution_time` once per process: on Linux it
 * is CPU time, accumulated from the moment the worker started and never reset between jobs. The
 * shipped image's php.ini sets 300 seconds for every SAPI, the worker runs for an hour
 * (`--max-time=3600`), and one finalization at the admitted ceilings costs tens of CPU seconds
 * (docs/operations/capacity.md). Without this, the job that happens to cross the worker's
 * 300th CPU second dies with a fatal error, whatever its own size, and is left mid-flight for the
 * resume sweep. `set_time_limit()` restarts the counter, so the limit becomes what php.ini says
 * it is: a per-job backstop beside the queue's own `--timeout`.
 *
 * A limit of 0 (unlimited, the CLI default without an ini file) is left alone, and so is a host
 * that lists `set_time_limit` in `disable_functions`: its jobs keep running under the limit as it
 * stands rather than failing before they start.
 */
final class RestartExecutionTimeLimit
{
    public function handle(JobProcessing $event): void
    {
        $limit = (int) ini_get('max_execution_time');

        if ($limit > 0 && function_exists('set_time_limit')) {
            set_time_limit($limit);
        }
    }
}

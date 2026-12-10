<?php

declare(strict_types=1);

/*
 * Runs several CPU-bound jobs through the queue in one process, as a worker does.
 *
 * Usage: php -d max_execution_time=<s> cpu-bound-jobs.php <jobs> <cpu-seconds-per-job>
 *
 * Prints one line per finished job. Started by RestartExecutionTimeLimitTest, which gives the
 * process a time limit shorter than the jobs' total and longer than any one of them.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;

require __DIR__.'/../../../vendor/autoload.php';

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** Spends its CPU seconds and nothing else: no I/O, no sleeping, which the limit would not count. */
final class BurnCpu implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly float $seconds) {}

    public function handle(): void
    {
        $until = self::cpu() + $this->seconds;

        while (self::cpu() < $until) {
            hash('sha256', random_bytes(64));
        }
    }

    private static function cpu(): float
    {
        $usage = getrusage();

        return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6
            + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
    }
}

[, $jobs, $seconds] = $argv + [null, '3', '0.5'];

for ($job = 1; $job <= (int) $jobs; $job++) {
    Bus::dispatchSync(new BurnCpu((float) $seconds));
    fwrite(STDOUT, "job {$job} finished\n");
}

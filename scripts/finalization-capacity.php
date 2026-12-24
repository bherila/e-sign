<?php

declare(strict_types=1);

/**
 * Measure finalization at the admitted document and document-set ceilings (issue #280).
 *
 * Runs each workload under each deployment profile in a fresh PHP process, through
 * tests/Capacity/FinalizationCapacityTest.php and the harness in tests/Support/Capacity, and
 * watches that process from outside: the resident set of its whole process tree (the worker and
 * any document-read children), the private working directory it stores into, and how it ended.
 * A worker that dies of memory exhaustion, is killed, or overruns the profile's job timeout is
 * reported as exactly that, never as a missing row.
 *
 * A development tool: it needs the dev dependencies and the tests/ tree, and runs the harness
 * against the in-memory test database with generated documents and the fixture seal key.
 *
 * Usage:
 *   php scripts/finalization-capacity.php [--workload=NAME|SPEC ...] [--profile=NAME ...]
 *                                         [--samples=N] [--repeat=N] [--out=DIR] [--no-export]
 *                                         [--job-timeout=SECONDS]
 *
 *   --workload   A name (control, single-image, single-text, aggregate-image, aggregate-text,
 *                count-image, count-text, pages) or <documents>x<pages>x<MiB>-<image|text>.
 *                Repeatable. Default: every named workload.
 *   --profile    docker | cpanel | cpanel-in-process. Repeatable. Default: docker and cpanel.
 *   --samples    Fresh-process runs of each case, for a timing range and median. Default 1.
 *   --repeat     Envelopes finalized one after another in each process. Default 1.
 *   --out        Where results.json, results.csv and per-run logs go. Default: a new
 *                directory under the system temporary directory.
 *   --job-timeout  Seconds one finalization job may run before the case is a timeout, instead
 *                of the profile's. For a smaller deployment's limit, or the runner's own tests.
 *
 * Exit status: 0 when every admitted case completed within its profile's hard limits, 1 when
 * any case failed (memory, timeout, killed, error), 2 on a usage error.
 *
 * See docs/operations/capacity.md.
 */
const PROFILES = [
    // The shipped image's worker role (.docker/scripts/entrypoint.sh): `-d memory_limit=1280M`
    // (ESIGN_WORKER_MEMORY_LIMIT's default; the web and scheduler roles keep php.ini's 512M,
    // issue #297) and --timeout=600. Document reads run in a child process there ('process').
    // Headroom is the same share of the limit as the other profiles': 1000 of 1280 MiB.
    'docker' => [
        'memory_limit' => '1280M',
        'isolation' => 'process',
        'job_timeout_seconds' => 600,
        'headroom_allocated_bytes' => 1000 * 1024 * 1024,
    ],
    // The documented cPanel cron line (`-d memory_limit=1G`) with a trusted isolation child.
    // esign:queue:work-bounded runs queue:work without --timeout; the job's own $timeout (600)
    // is what applies wherever pcntl is loaded. Without pcntl nothing interrupts the job.
    'cpanel' => [
        'memory_limit' => '1G',
        'isolation' => 'process',
        'job_timeout_seconds' => 600,
        'headroom_allocated_bytes' => 800 * 1024 * 1024,
    ],
    // The same, on a host that cannot start a child process: every read in the worker itself.
    'cpanel-in-process' => [
        'memory_limit' => '1G',
        'isolation' => 'in_process',
        'job_timeout_seconds' => 600,
        'headroom_allocated_bytes' => 800 * 1024 * 1024,
    ],
];

const NAMED_WORKLOADS = ['control', 'single-image', 'single-text', 'aggregate-image', 'aggregate-text', 'count-image', 'count-text', 'pages'];

/** Share of the job timeout a run may use and still count as having headroom (the issue's 80%). */
const TIME_HEADROOM = 0.8;

/** A runaway process is stopped here even when its profile has no job timeout to enforce. */
const HARD_CAP_SECONDS = 3600;

$root = dirname(__DIR__);

if (! is_file($root.'/vendor/bin/phpunit') || ! is_file($root.'/tests/Capacity/FinalizationCapacityTest.php')) {
    fwrite(STDERR, "This needs the development dependencies (composer install) and the tests/ tree.\n");
    exit(2);
}

$options = getopt('', ['workload:', 'profile:', 'samples:', 'repeat:', 'out:', 'no-export', 'job-timeout:', 'help']);

if ($options === false || isset($options['help'])) {
    fwrite(STDERR, "See the header of scripts/finalization-capacity.php for usage.\n");
    exit(isset($options['help']) ? 0 : 2);
}

$workloads = array_values((array) ($options['workload'] ?? NAMED_WORKLOADS));
$profiles = array_values((array) ($options['profile'] ?? ['docker', 'cpanel']));
$samples = max(1, (int) ($options['samples'] ?? 1));
$repeat = max(1, (int) ($options['repeat'] ?? 1));
$out = (string) ($options['out'] ?? sys_get_temp_dir().'/esign-capacity-'.date('Ymd-His'));
$jobTimeout = isset($options['job-timeout']) ? max(1, (int) $options['job-timeout']) : null;

foreach ($profiles as $profile) {
    if (! isset(PROFILES[$profile])) {
        fwrite(STDERR, 'Unknown profile "'.$profile.'"; use one of '.implode(', ', array_keys(PROFILES)).".\n");
        exit(2);
    }
}

if (! is_dir($out) && ! mkdir($out, 0700, true)) {
    fwrite(STDERR, "Cannot create {$out}.\n");
    exit(2);
}

$machine = machine($root);
fwrite(STDERR, sprintf(
    "Machine: %d CPU (%s), %s RAM, PHP %s. Results: %s\n",
    $machine['cpus'],
    $machine['cpu_model'] ?? 'unknown',
    $machine['memory_total_bytes'] === null ? 'unknown' : mib($machine['memory_total_bytes']),
    $machine['php_version'],
    $out,
));

$runs = [];

foreach ($workloads as $workload) {
    foreach ($profiles as $profile) {
        for ($sample = 1; $sample <= $samples; $sample++) {
            $limits = $jobTimeout === null ? PROFILES[$profile] : ['job_timeout_seconds' => $jobTimeout] + PROFILES[$profile];
            $run = runCase($root, $out, (string) $workload, $profile, $limits, $sample, $repeat, ! isset($options['no-export']));
            $runs[] = $run;
            fwrite(STDERR, sprintf(
                "  %-16s %-18s #%d  %-18s finalize %8ss  php peak %9s  tree rss %9s\n",
                $workload,
                $profile,
                $sample,
                $run['outcome'],
                $run['finalize_seconds'] ?? '-',
                $run['php_peak_allocated_bytes'] === null ? '-' : mib($run['php_peak_allocated_bytes']),
                $run['phases']['finalize']['tree_rss_peak_bytes'] ?? null ? mib($run['phases']['finalize']['tree_rss_peak_bytes']) : '-',
            ));
        }
    }
}

$summary = summarize($runs);
$report = ['machine' => $machine, 'profiles' => PROFILES, 'summary' => $summary, 'runs' => $runs];

file_put_contents($out.'/results.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
writeCsv($out.'/results.csv', $summary);
echo markdown($summary);

$failed = array_filter($runs, static fn (array $run): bool => ! in_array($run['outcome'], ['completed', 'admission_refused'], true));

exit($failed === [] ? 0 : 1);

// -----------------------------------------------------------------------------------------

/**
 * @param  array{memory_limit: string, isolation: string, job_timeout_seconds: int, headroom_allocated_bytes: int}  $profile
 * @return array<string, mixed>
 */
function runCase(string $root, string $out, string $workload, string $profileName, array $profile, int $sample, int $repeat, bool $export): array
{
    $slug = preg_replace('/[^A-Za-z0-9.-]+/', '_', $workload.'-'.$profileName.'-'.$sample);
    $phaseFile = $out.'/'.$slug.'.phase';
    $resultFile = $out.'/'.$slug.'.json';
    $logFile = $out.'/'.$slug.'.log';
    $errorLog = $out.'/'.$slug.'.errors';
    @unlink($phaseFile);
    @unlink($resultFile);
    @unlink($errorLog);

    $env = array_filter(getenv(), static fn (string $key): bool => ! in_array($key, ['TEST_TOKEN', 'LARAVEL_PARALLEL_TESTING', 'PARATEST', 'UNIQUE_TEST_TOKEN'], true), ARRAY_FILTER_USE_KEY);
    $env['ESIGN_CAPACITY_WORKLOAD'] = $workload;
    $env['ESIGN_CAPACITY_ISOLATION'] = $profile['isolation'];
    $env['ESIGN_CAPACITY_REPEAT'] = (string) $repeat;
    $env['ESIGN_CAPACITY_RESULT'] = $resultFile;
    $env['ESIGN_CAPACITY_PHASE_FILE'] = $phaseFile;
    $env['ESIGN_CAPACITY_EXPORT'] = $export ? '1' : '0';

    $command = [
        PHP_BINARY,
        '-d', 'memory_limit='.$profile['memory_limit'],
        '-d', 'max_execution_time=0',
        // PHPUnit reports a fatal error only as a "premature end"; the error log keeps its text.
        '-d', 'log_errors=1',
        '-d', 'error_log='.$errorLog,
        $root.'/vendor/bin/phpunit',
        '--configuration', $root.'/phpunit.xml',
        '--do-not-cache-result',
        $root.'/tests/Capacity/FinalizationCapacityTest.php',
    ];

    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'a']], $pipes, $root, $env);

    if (! is_resource($process)) {
        return ['workload' => $workload, 'profile' => $profileName, 'sample' => $sample, 'outcome' => 'failed', 'detail' => 'could not start'];
    }

    $pid = (int) proc_get_status($process)['pid'];
    $started = microtime(true);
    $phases = [];
    $current = null;
    $workDirectory = null;
    $timedOut = false;
    // One entry per finalization job: with --repeat the `finalize` phase spans several jobs, and
    // the job timeout is each job's, so each job is timed (and given its deadline) on its own.
    $jobs = [];
    $currentJob = null;

    while (true) {
        $status = proc_get_status($process);

        [$phase, $directory, $job] = readPhase($phaseFile);
        $workDirectory = $directory ?? $workDirectory;
        $now = microtime(true);

        if ($phase !== null && $phase !== $current) {
            if ($current !== null) {
                $phases[$current]['seconds'] = round($now - $phases[$current]['started'], 3);
            }

            $phases[$phase] ??= ['started' => $now, 'tree_rss_peak_bytes' => 0, 'work_directory_peak_bytes' => 0];
            $current = $phase;
        }

        // A read that found nothing says nothing: taking it for the first job would measure the
        // deadline from that job's start, and stop a run whose jobs all fit.
        $running = match (true) {
            $phase === null => $currentJob,
            $current === 'finalize' => $job ?? 1,
            default => null,
        };

        if ($running !== $currentJob) {
            if ($currentJob !== null) {
                $jobs[$currentJob]['seconds'] = round($now - $jobs[$currentJob]['started'], 3);
            }

            if ($running !== null) {
                $jobs[$running] ??= ['job' => $running, 'started' => $now, 'tree_rss_peak_bytes' => 0];
            }

            $currentJob = $running;
        }

        if (! $status['running']) {
            break;
        }

        $rss = treeRss($pid);
        $disk = $workDirectory === null ? 0 : directoryBytes($workDirectory);
        $key = $current ?? 'boot';
        $phases[$key] ??= ['started' => $started, 'tree_rss_peak_bytes' => 0, 'work_directory_peak_bytes' => 0];
        $phases[$key]['tree_rss_peak_bytes'] = max($phases[$key]['tree_rss_peak_bytes'], $rss ?? 0);
        $phases[$key]['work_directory_peak_bytes'] = max($phases[$key]['work_directory_peak_bytes'], $disk);

        if ($currentJob !== null) {
            $jobs[$currentJob]['tree_rss_peak_bytes'] = max($jobs[$currentJob]['tree_rss_peak_bytes'], $rss ?? 0);
        }

        $inJob = $currentJob !== null && ($now - $jobs[$currentJob]['started']) > $profile['job_timeout_seconds'];

        if ($inJob || ($now - $started) > HARD_CAP_SECONDS) {
            $timedOut = true;
            killTree($pid);
        }

        usleep(100_000);
    }

    $exit = $status['exitcode'];
    $signal = $status['signaled'] ? $status['termsig'] : null;
    proc_close($process);

    // The harness removes its own directory, but a fatal error (out of memory) or a kill skips that.
    if ($workDirectory !== null && str_starts_with(basename($workDirectory), 'esign-capacity-') && is_dir($workDirectory)) {
        removeTree($workDirectory);
    }

    if ($current !== null && ! isset($phases[$current]['seconds'])) {
        $phases[$current]['seconds'] = round(microtime(true) - $phases[$current]['started'], 3);
    }

    if ($currentJob !== null && ! isset($jobs[$currentJob]['seconds'])) {
        $jobs[$currentJob]['seconds'] = round(microtime(true) - $jobs[$currentJob]['started'], 3);
    }

    foreach ($phases as $name => $data) {
        unset($phases[$name]['started']);
    }

    foreach ($jobs as $index => $data) {
        unset($jobs[$index]['started']);
    }

    $result = is_file($resultFile) ? json_decode((string) file_get_contents($resultFile), true) : null;
    $log = (string) @file_get_contents($logFile)."\n".(string) @file_get_contents($errorLog);

    $outcome = match (true) {
        $timedOut => 'timeout',
        is_array($result) && ($result['admission']['accepted'] ?? null) === false => 'admission_refused',
        is_array($result) && isset($result['failure']) => 'finalization_failed',
        is_array($result) && $exit === 0 => 'completed',
        str_contains($log, 'Allowed memory size of') => 'out_of_memory',
        $signal !== null => 'killed',
        default => 'failed',
    };

    $finalize = is_array($result) ? ($result['finalize'] ?? null) : null;
    $stages = $finalize['stages'] ?? [];
    $peak = $stages['finalize']['peak_allocated'] ?? null;

    return [
        'workload' => $workload,
        'profile' => $profileName,
        'sample' => $sample,
        'outcome' => $outcome,
        'exit_code' => $exit,
        'signal' => $signal,
        'phase_at_exit' => $current,
        'detail' => $outcome === 'completed' ? null : tail($log, 25),
        'admission' => $result['admission'] ?? null,
        'set' => $result['set'] ?? null,
        'documents' => $result['documents'] ?? null,
        'finalize_seconds' => $finalize['seconds'] ?? ($phases['finalize']['seconds'] ?? null),
        'finalize_cpu_seconds' => $stages['finalize']['cpu_seconds'] ?? null,
        'php_peak_allocated_bytes' => $peak,
        'php_peak_used_bytes' => $stages['finalize']['peak_used'] ?? null,
        'php_baseline_allocated_bytes' => $finalize['baseline_allocated'] ?? null,
        'stages' => $stages,
        'repeat' => $result['repeat'] ?? null,
        'export' => $result['export'] ?? null,
        'verification' => $result['verification'] ?? null,
        'failure' => $result['failure'] ?? null,
        // `phases.finalize` is the whole batch of jobs; `jobs` is each job as the runner saw it.
        'phases' => $phases,
        'jobs' => array_values($jobs),
        'job_seconds_max' => $jobs === [] ? null : max(array_column($jobs, 'seconds')),
        'limits' => [
            'memory_limit_bytes' => bytesOf($profile['memory_limit']),
            'job_timeout_seconds' => $profile['job_timeout_seconds'],
            'headroom_allocated_bytes' => $profile['headroom_allocated_bytes'],
            'headroom_seconds' => (int) round($profile['job_timeout_seconds'] * TIME_HEADROOM),
        ],
    ];
}

/**
 * @return array{0: string|null, 1: string|null, 2: int|null} The phase, the harness's working
 *                                                            directory, and the running job.
 */
function readPhase(string $file): array
{
    $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : false;

    if ($lines === false || $lines === []) {
        return [null, null, null];
    }

    return [
        trim((string) $lines[0]) ?: null,
        isset($lines[1]) && $lines[1] !== '' ? $lines[1] : null,
        isset($lines[2]) && ctype_digit(trim($lines[2])) ? (int) trim($lines[2]) : null,
    ];
}

/** Resident bytes of a process and every descendant, from /proc; null where /proc is absent. */
function treeRss(int $pid): ?int
{
    if (! is_dir('/proc/'.$pid)) {
        return null;
    }

    $children = [];

    foreach (glob('/proc/[0-9]*/stat') ?: [] as $stat) {
        $line = @file_get_contents($stat);

        if ($line === false || ($close = strrpos($line, ')')) === false) {
            continue;
        }

        $fields = explode(' ', trim(substr($line, $close + 2)));
        $children[(int) ($fields[1] ?? 0)][] = (int) basename(dirname($stat));
    }

    $total = 0;
    $queue = [$pid];

    while ($queue !== []) {
        $current = array_shift($queue);
        $statm = @file_get_contents('/proc/'.$current.'/statm');

        if ($statm !== false) {
            $total += (int) (explode(' ', $statm)[1] ?? 0) * 4096;
        }

        foreach ($children[$current] ?? [] as $child) {
            $queue[] = $child;
        }
    }

    return $total;
}

function killTree(int $pid): void
{
    foreach (glob('/proc/[0-9]*/stat') ?: [] as $stat) {
        $line = (string) @file_get_contents($stat);
        $close = strrpos($line, ')');

        if ($close !== false && (int) (explode(' ', trim(substr($line, $close + 2)))[1] ?? 0) === $pid) {
            killTree((int) basename(dirname($stat)));
        }
    }

    if (function_exists('posix_kill')) {
        posix_kill($pid, 9);
    }
}

function directoryBytes(string $directory): int
{
    if (! is_dir($directory)) {
        return 0;
    }

    $total = 0;

    try {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            $total += $file->isFile() ? (int) $file->getSize() : 0;
        }
    } catch (Throwable) {
        // A file removed while it was being counted; the next sample sees the settled tree.
    }

    return $total;
}

function removeTree(string $directory): void
{
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($entries as $entry) {
        $entry->isDir() && ! $entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }

    @rmdir($directory);
}

/** @return array<string, mixed> */
function machine(string $root): array
{
    $cpuinfo = (string) @file_get_contents('/proc/cpuinfo');
    $meminfo = (string) @file_get_contents('/proc/meminfo');
    preg_match('/^model name\s*:\s*(.+)$/m', $cpuinfo, $model);
    preg_match('/^MemTotal:\s*(\d+) kB$/m', $meminfo, $memory);
    $cgroupMax = trim((string) @file_get_contents('/sys/fs/cgroup/memory.max'));

    return [
        'cpus' => (int) (trim((string) shell_exec('nproc 2>/dev/null')) ?: substr_count($cpuinfo, "\nprocessor") + 1),
        'cpu_model' => $model[1] ?? null,
        'memory_total_bytes' => isset($memory[1]) ? (int) $memory[1] * 1024 : null,
        'cgroup_memory_max' => $cgroupMax === '' ? null : $cgroupMax,
        'os' => php_uname('s').' '.php_uname('r').' '.php_uname('m'),
        'php_version' => PHP_VERSION,
        'pcntl' => extension_loaded('pcntl'),
        'proc_open' => function_exists('proc_open'),
        'commit' => trim((string) shell_exec('git -C '.escapeshellarg($root).' rev-parse HEAD 2>/dev/null')) ?: null,
        'composer_lock_sha256' => is_file($root.'/composer.lock') ? hash_file('sha256', $root.'/composer.lock') : null,
        'measured_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
}

/**
 * One row per workload and profile: the samples' timing range and median, the worst memory.
 *
 * @param  list<array<string, mixed>>  $runs
 * @return list<array<string, mixed>>
 */
function summarize(array $runs): array
{
    $groups = [];

    foreach ($runs as $run) {
        $groups[$run['workload'].'|'.$run['profile']][] = $run;
    }

    $rows = [];

    foreach ($groups as $group) {
        $first = $group[0];
        $seconds = array_values(array_filter(array_column($group, 'finalize_seconds'), 'is_numeric'));
        sort($seconds);
        // The job timeout is per job: with --repeat, the slowest job of any sample is what must fit.
        $jobSeconds = array_values(array_filter([...$seconds, ...array_column($group, 'job_seconds_max')], 'is_numeric'));
        $peaks = array_filter(array_column($group, 'php_peak_allocated_bytes'), 'is_int');
        $rss = array_map(static fn (array $run): int => (int) ($run['phases']['finalize']['tree_rss_peak_bytes'] ?? 0), $group);
        $outcomes = array_unique(array_column($group, 'outcome'));
        $limits = $first['limits'];
        $median = $seconds === [] ? null : $seconds[intdiv(count($seconds), 2)];
        $peak = $peaks === [] ? null : max($peaks);
        $stages = $first['stages'] ?? [];

        $rows[] = [
            'workload' => $first['workload'],
            'profile' => $first['profile'],
            'outcome' => implode('+', $outcomes),
            'documents' => $first['set']['documents'] ?? null,
            'pages' => $first['set']['pages'] ?? null,
            'set_bytes' => $first['set']['bytes'] ?? null,
            'samples' => count($group),
            'finalize_seconds_min' => $seconds[0] ?? null,
            'finalize_seconds_median' => $median,
            'finalize_seconds_max' => $seconds === [] ? null : $seconds[count($seconds) - 1],
            'finalize_cpu_seconds_max' => max(array_map(static fn (array $run): float => (float) ($run['finalize_cpu_seconds'] ?? 0), $group)) ?: null,
            'php_peak_allocated_bytes' => $peak,
            'php_peak_used_bytes' => max(array_map(static fn (array $run): int => (int) ($run['php_peak_used_bytes'] ?? 0), $group)),
            'tree_rss_peak_bytes' => max($rss) ?: null,
            'assemble_seconds' => $stages['assemble']['seconds'] ?? null,
            'seal_seconds' => $stages['seal']['seconds'] ?? null,
            'validate_seconds' => $stages['validate']['seconds'] ?? null,
            'store_seconds' => $stages['store']['seconds'] ?? null,
            'export_seconds' => $first['export']['seconds'] ?? null,
            'artifact_bytes' => $first['verification']['artifact_bytes'] ?? null,
            'work_directory_peak_bytes' => max(array_map(static fn (array $run): int => max(array_map(static fn (array $phase): int => (int) $phase['work_directory_peak_bytes'], $run['phases'] ?: [['work_directory_peak_bytes' => 0]])), $group)),
            'memory_limit_bytes' => $limits['memory_limit_bytes'],
            'job_timeout_seconds' => $limits['job_timeout_seconds'],
            'within_hard_limits' => in_array($first['outcome'], ['completed', 'admission_refused'], true) && count($outcomes) === 1
                ? ($first['outcome'] === 'completed' ? $peak !== null && $peak <= $limits['memory_limit_bytes'] && max($jobSeconds) <= $limits['job_timeout_seconds'] : null)
                : false,
            'within_headroom' => $outcomes !== ['completed'] || $peak === null || $seconds === [] ? null
                : $peak <= $limits['headroom_allocated_bytes'] && max($jobSeconds) <= $limits['headroom_seconds'],
        ];
    }

    return $rows;
}

/** @param  list<array<string, mixed>>  $rows */
function writeCsv(string $path, array $rows): void
{
    $handle = fopen($path, 'w');

    if ($handle === false || $rows === []) {
        return;
    }

    fputcsv($handle, array_keys($rows[0]), escape: '');

    foreach ($rows as $row) {
        fputcsv($handle, array_map(static fn (mixed $value): string => is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value, $row), escape: '');
    }

    fclose($handle);
}

/** @param  list<array<string, mixed>>  $rows */
function markdown(array $rows): string
{
    $out = "| Workload | Profile | Outcome | Docs | Pages | Set | Finalize s (min/med/max) | PHP peak alloc | Tree RSS peak | Within limits | Headroom |\n"
        ."|---|---|---|---:|---:|---:|---:|---:|---:|---|---|\n";

    foreach ($rows as $row) {
        $out .= sprintf(
            "| %s | %s | %s | %s | %s | %s | %s | %s | %s | %s | %s |\n",
            $row['workload'],
            $row['profile'],
            $row['outcome'],
            $row['documents'] ?? '-',
            $row['pages'] ?? '-',
            $row['set_bytes'] === null ? '-' : mib($row['set_bytes']),
            $row['finalize_seconds_median'] === null ? '-' : sprintf('%.1f / %.1f / %.1f', $row['finalize_seconds_min'], $row['finalize_seconds_median'], $row['finalize_seconds_max']),
            $row['php_peak_allocated_bytes'] === null ? '-' : mib($row['php_peak_allocated_bytes']),
            $row['tree_rss_peak_bytes'] === null ? '-' : mib($row['tree_rss_peak_bytes']),
            $row['within_hard_limits'] === null ? 'n/a' : ($row['within_hard_limits'] ? 'yes' : 'NO'),
            $row['within_headroom'] === null ? 'n/a' : ($row['within_headroom'] ? 'yes' : 'no'),
        );
    }

    return $out;
}

function mib(int|float $bytes): string
{
    return sprintf('%.1f MiB', $bytes / 1048576);
}

function bytesOf(string $limit): int
{
    $value = (int) $limit;

    return match (strtoupper(substr($limit, -1))) {
        'G' => $value * 1024 ** 3,
        'M' => $value * 1024 ** 2,
        'K' => $value * 1024,
        default => $value,
    };
}

function tail(string $text, int $lines): string
{
    return implode("\n", array_slice(explode("\n", rtrim($text)), -$lines));
}

<?php

declare(strict_types=1);

namespace Tests\Support\Capacity;

use Closure;

/**
 * Wall time and PHP memory per stage of a finalization, for the capacity harness (issue #280).
 *
 * Stages nest — `finalize` contains every `assemble`, `seal`, `validate` and `store` call — so
 * PHP's single peak counter is folded into every open stage before it is reset at each
 * boundary. Each stage therefore reports the highest memory PHP reached while it was open,
 * whatever ran inside it. "Allocated" is what the Zend allocator took from the system
 * (`memory_get_peak_usage(true)`, what `memory_limit` is enforced against); "used" is what PHP
 * values occupied inside it.
 *
 * Each stage also records this process's CPU time, because that, not wall time, is what PHP's
 * `max_execution_time` counts on Linux.
 *
 * Document reads at finalization can run in a child process (docs/adr/0006); that memory is
 * not PHP's, so the largest child resident set seen so far (`getrusage(RUSAGE_CHILDREN)`) is
 * recorded at the end of each stage beside it.
 */
final class StageRecorder
{
    /** @var list<array{name: string, peak_allocated: int, peak_used: int}> */
    private array $open = [];

    /** @var array<string, array{calls: int, seconds: float, max_seconds: float, cpu_seconds: float, peak_allocated: int, peak_used: int, children_max_rss_kib: int|null}> */
    private array $stages = [];

    private bool $enabled = true;

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function measure(string $name, Closure $work): mixed
    {
        if (! $this->enabled) {
            return $work();
        }

        $this->fold();
        $this->open[] = ['name' => $name, 'peak_allocated' => memory_get_usage(true), 'peak_used' => memory_get_usage()];
        $started = hrtime(true);
        $cpu = self::cpuSeconds();

        try {
            return $work();
        } finally {
            $seconds = (hrtime(true) - $started) / 1e9;
            $this->fold();
            $stage = array_pop($this->open);
            $entry = $this->stages[$name] ?? ['calls' => 0, 'seconds' => 0.0, 'max_seconds' => 0.0, 'cpu_seconds' => 0.0, 'peak_allocated' => 0, 'peak_used' => 0, 'children_max_rss_kib' => null];

            $entry['calls']++;
            $entry['seconds'] += $seconds;
            $entry['cpu_seconds'] += self::cpuSeconds() - $cpu;
            $entry['max_seconds'] = max($entry['max_seconds'], $seconds);
            $entry['peak_allocated'] = max($entry['peak_allocated'], $stage['peak_allocated']);
            $entry['peak_used'] = max($entry['peak_used'], $stage['peak_used']);
            $entry['children_max_rss_kib'] = self::childrenMaxRssKib();

            $this->stages[$name] = $entry;
        }
    }

    /** Stop recording: verification after the measured run must not count as a stage. */
    public function disable(): void
    {
        $this->enabled = false;
    }

    /**
     * @return array<string, array{calls: int, seconds: float, max_seconds: float, cpu_seconds: float, peak_allocated: int, peak_used: int, children_max_rss_kib: int|null}>
     */
    public function stages(): array
    {
        return array_map(static function (array $entry): array {
            $entry['seconds'] = round($entry['seconds'], 3);
            $entry['cpu_seconds'] = round($entry['cpu_seconds'], 3);
            $entry['max_seconds'] = round($entry['max_seconds'], 3);

            return $entry;
        }, $this->stages);
    }

    /** The largest resident set of any child process this one has waited for, or null where unknown. */
    public static function childrenMaxRssKib(): ?int
    {
        $usage = getrusage(1);

        // Linux reports kilobytes; a host that reports nothing reports zero.
        return is_array($usage) && ($usage['ru_maxrss'] ?? 0) > 0 ? (int) $usage['ru_maxrss'] : null;
    }

    /**
     * CPU time this process has used, user plus system. On Linux PHP's `max_execution_time`
     * counts this, not wall time, and a CLI worker's count is never reset between jobs.
     */
    public static function cpuSeconds(): float
    {
        $usage = getrusage(0);

        if (! is_array($usage)) {
            return 0.0;
        }

        return ($usage['ru_utime.tv_sec'] ?? 0) + ($usage['ru_utime.tv_usec'] ?? 0) / 1e6
            + ($usage['ru_stime.tv_sec'] ?? 0) + ($usage['ru_stime.tv_usec'] ?? 0) / 1e6;
    }

    /** Fold PHP's peak counters into every open stage, then start a fresh peak window. */
    private function fold(): void
    {
        $allocated = memory_get_peak_usage(true);
        $used = memory_get_peak_usage();

        foreach ($this->open as $index => $stage) {
            $this->open[$index]['peak_allocated'] = max($stage['peak_allocated'], $allocated);
            $this->open[$index]['peak_used'] = max($stage['peak_used'], $used);
        }

        memory_reset_peak_usage();
    }
}

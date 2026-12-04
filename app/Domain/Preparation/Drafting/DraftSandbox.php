<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\Factory;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Runs one render in a directory of its own, with nothing of this application's in reach.
 *
 * - **A fresh directory** under `esign.drafting.work_path`, holding only the source; removed
 *   afterwards whatever happened. The engine's working directory, HOME and TMPDIR are all it.
 * - **An empty environment** (`env -i`): no database password, mail key or app key is passed
 *   on. What is set is PATH and what confines TeX: `openin_any=p` and `openout_any=p` keep
 *   every file pdfTeX opens inside the directory and the TeX trees (no absolute paths, no
 *   `..`, no dot files), `shell_escape=f` refuses `\write18`, and TEXMFVAR keeps its caches in
 *   the directory too.
 * - **A wall-clock deadline**, after which the process is killed.
 * - **A file-size ceiling** (`prlimit --fsize`) where util-linux's `prlimit` is installed, so a
 *   loop that writes pages cannot fill the disk before the deadline. Where it is not, the
 *   deadline alone bounds it, and the engines command says so.
 *
 * The output is read only if it is a PDF and within `esign.drafting.max_output_bytes`.
 */
final readonly class DraftSandbox
{
    /**
     * @param  array<string, string>  $binaries  Absolute paths: `env`, and optionally `prlimit`.
     */
    public function __construct(
        private Factory $processes,
        private string $workPath,
        private string $path,
        private array $binaries,
        private int $timeoutSeconds,
        private int $maxOutputBytes,
        private int $maxFileBytes,
    ) {}

    /**
     * @param  string  $sourceName  The file name the source is written to.
     * @param  list<array{command: list<string>, log?: string|null, passes?: int}>  $steps  Run in
     *                                                                                      order, each
     *                                                                                      in the same
     *                                                                                      directory and
     *                                                                                      under the same
     *                                                                                      confinement.
     *                                                                                      The binary is
     *                                                                                      an absolute
     *                                                                                      path.
     * @param  string  $outputName  The file name the last step writes its PDF to.
     *
     * @throws DraftRenderFailed
     */
    public function run(string $sourceName, string $source, array $steps, string $outputName): string
    {
        $dir = $this->makeDirectory();

        try {
            file_put_contents($dir.'/'.$sourceName, $source);

            foreach ($steps as $step) {
                for ($pass = 1; $pass <= max(1, $step['passes'] ?? 1); $pass++) {
                    $this->runOnce($dir, $step['command'], $step['log'] ?? null);
                }
            }

            return $this->output($dir.'/'.$outputName);
        } finally {
            self::remove($dir);
        }
    }

    /** Whether file sizes are capped by prlimit, or only by the deadline. */
    public function capsFileSize(): bool
    {
        return isset($this->binaries['prlimit']) && $this->binaries['prlimit'] !== '';
    }

    /**
     * @param  list<string>  $command
     *
     * @throws DraftRenderFailed
     */
    private function runOnce(string $dir, array $command, ?string $logName): void
    {
        try {
            $result = $this->processes
                ->path($dir)
                ->timeout(max(1, $this->timeoutSeconds))
                ->run($this->wrap($dir, $command));
        } catch (ProcessTimedOutException) {
            throw new DraftRenderFailed(
                'Rendering took longer than '.$this->timeoutSeconds.' seconds and was stopped. Look for a loop in the draft, or make it shorter.',
                DraftRenderFailed::TIMED_OUT,
            );
        } catch (Throwable $unstarted) {
            throw new DraftRenderFailed('The renderer could not be started.', DraftRenderFailed::ENGINE_UNAVAILABLE);
        }

        if ($result->exitCode() !== 0) {
            $errors = $this->errors($dir, $logName, $result->errorOutput().$result->output());

            throw new DraftRenderFailed(
                'The draft could not be rendered: '.($errors[0] ?? 'the renderer reported an error.'),
                DraftRenderFailed::RENDER_FAILED,
                ['errors' => $errors],
            );
        }
    }

    /**
     * @param  list<string>  $command
     * @return list<string>
     */
    private function wrap(string $dir, array $command): array
    {
        $env = [
            'PATH='.$this->path,
            'HOME='.$dir,
            'TMPDIR='.$dir,
            'LANG=C.UTF-8',
            'LC_ALL=C.UTF-8',
            'openin_any=p',
            'openout_any=p',
            'shell_escape=f',
            'TEXMFVAR='.$dir.'/.texmf-var',
            'TEXMFCONFIG='.$dir.'/.texmf-config',
            'TEXMFOUTPUT='.$dir,
            // Long lines in the log, so an error is one line to read rather than three.
            'max_print_line=10000',
        ];

        $limit = $this->capsFileSize()
            ? [$this->binaries['prlimit'], '--fsize='.max(1, $this->maxFileBytes), '--']
            : [];

        return [$this->binaries['env'], '-i', ...$env, ...$limit, ...$command];
    }

    /**
     * @throws DraftRenderFailed
     */
    private function output(string $file): string
    {
        if (! is_file($file)) {
            throw new DraftRenderFailed('The renderer finished without producing a PDF.', DraftRenderFailed::OUTPUT_INVALID);
        }

        $size = (int) filesize($file);

        if ($size > $this->maxOutputBytes) {
            throw new DraftRenderFailed(
                'The rendered PDF is larger than the '.$this->maxOutputBytes.'-byte limit.',
                DraftRenderFailed::OUTPUT_INVALID,
            );
        }

        $bytes = (string) file_get_contents($file);

        if (! str_starts_with($bytes, '%PDF-')) {
            throw new DraftRenderFailed('The renderer produced something that is not a PDF.', DraftRenderFailed::OUTPUT_INVALID);
        }

        return $bytes;
    }

    /**
     * The engine's first few errors, without the render directory's path: TeX's `!` lines and
     * `file:line: message` lines, else Pandoc's own messages.
     *
     * @return list<string>
     */
    private function errors(string $dir, ?string $logName, string $output): array
    {
        $log = $logName !== null && is_file($dir.'/'.$logName) ? (string) file_get_contents($dir.'/'.$logName, length: 1_048_576) : '';
        $text = str_replace([$dir.'/', $dir], ['', '.'], $log."\n".$output);
        $lines = preg_split('/\R/', $text) ?: [];

        $lines = array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''));

        // TeX marks an error with `!`, or `file:line:` under -file-line-error.
        $errors = array_values(array_filter($lines, static fn (string $l): bool => str_starts_with($l, '!')
            || preg_match('/^[^\s:]+\.(tex|md):\d+:/', $l) === 1));

        // Pandoc's own failures say "Error"; failing that, the last thing the engine said.
        if ($errors === []) {
            $errors = array_values(array_filter($lines, static fn (string $l): bool => stripos($l, 'error') !== false));
        }

        if ($errors === []) {
            $errors = array_slice($lines, -3);
        }

        return array_slice(array_values(array_unique(array_map(
            static fn (string $line): string => Str::limit($line, 300),
            $errors,
        ))), 0, 8);
    }

    private function makeDirectory(): string
    {
        if (! is_dir($this->workPath) && ! @mkdir($this->workPath, 0700, true) && ! is_dir($this->workPath)) {
            throw new RuntimeException('The drafting work directory could not be created.');
        }

        $dir = rtrim($this->workPath, '/').'/render-'.Str::lower((string) Str::ulid());

        if (! mkdir($dir, 0700)) {
            throw new RuntimeException('A drafting render directory could not be created.');
        }

        return $dir;
    }

    private static function remove(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }
}

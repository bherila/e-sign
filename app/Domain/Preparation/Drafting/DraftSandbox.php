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
 * - **Kernel file confinement** (Landlock, through util-linux's `setpriv`): the engine can read
 *   only its own install tree and the system's shared libraries and data, and write only the
 *   render directory. This is what keeps `\input{/etc/passwd}` and `\input{../../.env}` out:
 *   TeX Live 2026 made kpathsea's `openin_any` a no-op, so TeX no longer refuses such reads
 *   itself. Rendering is refused where `setpriv` is missing or the kernel cannot apply the
 *   rules; nothing ever renders unconfined.
 * - **An empty environment** (`env -i`): no database password, mail key or app key is passed
 *   on. What is set is PATH and TeX's own settings: `openout_any=p` keeps what pdfTeX writes
 *   inside the directory, `shell_escape=f` refuses `\write18`, and TEXMFVAR keeps its caches
 *   in the directory too.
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
     * The filesystem rights Landlock is told to handle: everything in its first ABI (Linux 5.13),
     * so the rules apply on any kernel that has Landlock at all. Whatever no rule grants is denied.
     */
    private const string HANDLED = 'execute,write-file,read-file,read-dir,remove-dir,remove-file,make-char,make-dir,make-reg,make-sock,make-fifo,make-block,make-sym';

    private const string READ = 'read-file,read-dir,execute';

    private const string WRITE = 'read-file,read-dir,write-file,make-reg,make-dir,remove-file,remove-dir';

    /**
     * Read-only for every engine, where they exist: shared libraries, shared data (fonts, a
     * distribution's TeX trees under /usr/share), a distribution TeX's configuration and
     * generated formats, and the system's programs. kpathsea runs `mktexpk`, a shell script, to
     * generate a bitmap font a document needs and the install lacks; whatever it runs inherits
     * these same rules. /usr/local is left out: PHP's own configuration lives there.
     */
    private const array SYSTEM_READ = ['/usr/bin', '/usr/lib', '/usr/lib64', '/usr/share', '/etc/ld.so.cache', '/etc/texmf', '/var/lib/texmf'];

    /** Files any engine may also write: `mktexpk` and kpathsea send output to /dev/null. */
    private const array SYSTEM_WRITE = ['/dev/null'];

    /**
     * @param  array<string, string>  $binaries  Absolute paths: `env` and `setpriv`, and optionally
     *                                           `prlimit`.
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

    /** Whether a `setpriv` binary is configured, without which nothing is rendered. */
    public function canConfine(): bool
    {
        $setpriv = $this->binaries['setpriv'] ?? '';

        return str_starts_with($setpriv, '/') && is_file($setpriv) && is_executable($setpriv);
    }

    /**
     * Whether this kernel applies the confinement: runs `env --version` under an empty rule set
     * that grants reading everything, which fails where Landlock is missing or disabled.
     */
    public function probeConfinement(): bool
    {
        if (! $this->canConfine()) {
            return false;
        }

        try {
            return $this->processes->timeout(10)->run([
                $this->binaries['setpriv'], '--landlock-access', 'fs:'.self::HANDLED,
                '--landlock-rule', 'path-beneath:'.self::READ.':/',
                '--', $this->binaries['env'], '--version',
            ])->successful();
        } catch (Throwable) {
            return false;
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
        if (! $this->canConfine()) {
            throw new DraftRenderFailed(
                'setpriv (util-linux 2.40 or later) is not installed on this deployment, so the renderer cannot be confined and nothing is rendered.',
                DraftRenderFailed::ENGINE_UNAVAILABLE,
                ['engine' => 'setpriv'],
            );
        }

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

        if ($result->exitCode() !== 0 && str_starts_with(ltrim($result->errorOutput()), 'setpriv:')) {
            throw new DraftRenderFailed(
                'This server\'s kernel cannot confine the renderer (Landlock), so nothing is rendered.',
                DraftRenderFailed::ENGINE_UNAVAILABLE,
                ['engine' => 'setpriv'],
            );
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
            // No openin_any: TeX Live 2026 ignores it, and where older trees still honour it, it
            // would refuse a read before the kernel rules were ever exercised.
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

        return [$this->binaries['env'], '-i', ...$env, ...$limit, ...$this->confine($dir, $command[0]), ...$command];
    }

    /**
     * `setpriv` with the Landlock rules for one engine: read and execute its own install tree,
     * read the system paths, read and write the render directory. Innermost, so only the engine
     * itself runs under the rules.
     *
     * @return list<string>
     */
    private function confine(string $dir, string $binary): array
    {
        $rules = [];

        foreach ([...self::SYSTEM_READ, ...self::installTree($binary)] as $path) {
            if (file_exists($path)) {
                $rules[$path] = is_dir($path) ? self::READ : 'read-file';
            }
        }

        foreach (self::SYSTEM_WRITE as $path) {
            if (file_exists($path)) {
                $rules[$path] = 'read-file,write-file';
            }
        }

        $rules[$dir] = self::WRITE;

        $argv = [$this->binaries['setpriv'], '--landlock-access', 'fs:'.self::HANDLED];

        foreach ($rules as $path => $access) {
            array_push($argv, '--landlock-rule', 'path-beneath:'.$access.':'.$path);
        }

        $argv[] = '--';

        return $argv;
    }

    /**
     * Where an engine's own files are: its directory, and for a self-contained install such as
     * TeX Live's (`<root>/bin/<platform>/pdftex`) or Pandoc's (`<root>/bin/pandoc`) the root above
     * its `bin`, so the engine can read its TeX trees and support files. Never `/`, `/usr` or
     * `/usr/local`: a distribution's engine reads its trees through the system paths instead.
     *
     * @return list<string>
     */
    public static function installTree(string $binary): array
    {
        $real = realpath($binary);

        if ($real === false) {
            return [];
        }

        $paths = [dirname($real)];
        $parts = explode('/', dirname($real));
        $bin = array_search('bin', array_reverse($parts, true), true);

        if (is_int($bin)) {
            $root = implode('/', array_slice($parts, 0, $bin));

            if (! in_array($root, ['', '/usr', '/usr/local'], true)) {
                $paths[] = $root;
            }
        }

        return array_values(array_unique($paths));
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

        $lines = array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''
            // pdfTeX's banner under -file-line-error, which the "error" fallback below would pick.
            && $l !== 'file:line:error style messages enabled.'));

        // A read the kernel refused is fatal to pdfTeX, and it says so without `!`, naming its own
        // binary: `<engine path>: /etc/passwd: Permission denied`. Say it in the draft's terms.
        $denied = [];
        foreach ($lines as $line) {
            if (preg_match('/:\s+(\S+):\s+Permission denied$/D', $line, $m) === 1) {
                $denied[] = 'Reading '.$m[1].' is not allowed: a draft can use only its own text and the installed TeX packages.';
            }
        }

        // TeX marks an error with `!`, or `file:line:` under -file-line-error.
        $errors = [...$denied, ...array_values(array_filter($lines, static fn (string $l): bool => str_starts_with($l, '!')
            || preg_match('/^[^\s:]+\.(tex|md):\d+:/', $l) === 1))];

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

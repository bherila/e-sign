<?php

declare(strict_types=1);

namespace Tests\Feature\Preparation\Drafting;

use App\Domain\Preparation\Drafting\DraftEngine;
use App\Domain\Preparation\Drafting\DraftFormat;
use App\Domain\Preparation\Drafting\DraftRenderer;
use App\Domain\Preparation\Drafting\DraftRenderFailed;
use App\Domain\Preparation\Drafting\DraftSandbox;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * The renderer's contract with the sandbox, checked with a faked process: what runs, with what
 * around it, and what comes back. DraftRenderingTest runs the real engines where installed.
 */
final class DraftRendererTest extends TestCase
{
    private string $work;

    /** A stand-in for util-linux's setpriv: an executable that succeeds. */
    private string $setpriv;

    protected function setUp(): void
    {
        parent::setUp();

        $this->work = sys_get_temp_dir().'/esign-drafting-test-'.bin2hex(random_bytes(4));
        $this->setpriv = sys_get_temp_dir().'/esign-fake-setpriv-'.bin2hex(random_bytes(4));
        file_put_contents($this->setpriv, "#!/bin/sh\nexit 0\n");
        chmod($this->setpriv, 0755);

        config([
            'esign.drafting.enabled' => true,
            'esign.drafting.work_path' => $this->work,
            'esign.drafting.binaries.pandoc' => '/usr/bin/true',
            'esign.drafting.binaries.pdflatex' => '/usr/bin/true',
            'esign.drafting.binaries.env' => '/usr/bin/env',
            'esign.drafting.binaries.prlimit' => '/usr/bin/prlimit',
            'esign.drafting.binaries.setpriv' => $this->setpriv,
            'esign.drafting.max_file_bytes' => 5_000_000,
        ]);
    }

    protected function tearDown(): void
    {
        @rmdir($this->work);
        @unlink($this->setpriv);

        parent::tearDown();
    }

    public function test_latex_runs_pdftex_confined_with_nothing_of_the_application_in_its_environment(): void
    {
        $sources = [];
        Process::fake(function (PendingProcess $process) use (&$sources) {
            $sources[] = (string) file_get_contents($process->path.'/draft.tex');
            file_put_contents($process->path.'/draft.pdf', '%PDF-1.7 rendered');

            return Process::result();
        });

        $rendered = $this->renderer()->render(DraftFormat::Latex, 'Dear {{ name }},', ['name' => 'R&D']);

        $this->assertSame('%PDF-1.7 rendered', $rendered->bytes);
        $this->assertSame(DraftEngine::Pdflatex, $rendered->engine);
        $this->assertSame(['Dear R\\&D,', 'Dear R\\&D,'], $sources, 'Two passes over the filled source.');

        Process::assertRanTimes(function (PendingProcess $process): bool {
            $argv = $process->command;
            $this->assertIsArray($argv);
            $this->assertSame(['/usr/bin/env', '-i'], array_slice($argv, 0, 2));

            $env = array_values(array_filter($argv, static fn (string $a): bool => preg_match('/^[A-Za-z_]+=/', $a) === 1));
            $names = array_map(static fn (string $a): string => strstr($a, '=', true), $env);
            $this->assertEqualsCanonicalizing(
                ['PATH', 'HOME', 'TMPDIR', 'LANG', 'LC_ALL', 'openout_any', 'shell_escape', 'TEXMFVAR', 'TEXMFCONFIG', 'TEXMFOUTPUT', 'max_print_line'],
                $names,
            );
            $this->assertContains('openout_any=p', $argv);
            $this->assertContains('shell_escape=f', $argv);
            $this->assertContains('HOME='.$process->path, $argv);
            $this->assertNotContains('APP_KEY', $names);

            $prlimit = array_search('/usr/bin/prlimit', $argv, true);
            $this->assertIsInt($prlimit);
            $this->assertSame(['/usr/bin/prlimit', '--fsize=5000000', '--', $this->setpriv], array_slice($argv, $prlimit, 4));
            $this->assertConfinedTo($argv, (string) $process->path, '/usr/bin/true');
            $this->assertContains('-halt-on-error', $argv);
            $this->assertStringStartsWith($this->work.'/render-', (string) $process->path);

            return true;
        }, 2);

        $this->assertSame([], glob($this->work.'/*') ?: [], 'The render directory is removed.');
    }

    public function test_markdown_runs_pandoc_to_latex_then_pdftex_never_pandocs_own_pdf(): void
    {
        $commands = [];
        Process::fake(function (PendingProcess $process) use (&$commands) {
            $commands[] = (array) $process->command;
            file_put_contents($process->path.'/draft.pdf', '%PDF-1.7 md');

            return Process::result();
        });

        $this->renderer()->render(DraftFormat::Markdown, '# {{ title }}', ['title' => 'Terms']);

        $this->assertCount(3, $commands, 'Pandoc once, then pdfTeX twice.');

        $pandoc = $commands[0];
        $at = array_search('--sandbox', $pandoc, true);
        $this->assertIsInt($at);
        $this->assertSame(
            ['/usr/bin/true', '--sandbox', '--from=markdown-raw_tex-raw_html-raw_attribute', '--to=latex', '--standalone', '--output=draft.tex', 'draft.md'],
            array_slice($pandoc, $at - 1),
        );
        $this->assertEmpty(array_filter($pandoc, static fn (string $a): bool => str_starts_with($a, '--pdf-engine')));
        $this->assertContains('openout_any=p', $pandoc, 'Pandoc runs inside the same confinement.');
        $this->assertContains($this->setpriv, $pandoc, 'Pandoc runs under the same kernel rules.');

        foreach ([$commands[1], $commands[2]] as $pdftex) {
            $this->assertSame(['-no-shell-escape', '-interaction=nonstopmode', '-halt-on-error', '-file-line-error', 'draft.tex'], array_slice($pdftex, -5));
        }
    }

    public function test_without_prlimit_the_engine_runs_directly_under_the_deadline(): void
    {
        config(['esign.drafting.binaries.prlimit' => '']);
        Process::fake(function (PendingProcess $process) {
            file_put_contents($process->path.'/draft.pdf', '%PDF-1.7');

            return Process::result();
        });

        $this->assertFalse($this->renderer()->capsFileSize());
        $this->renderer()->render(DraftFormat::Latex, 'x', []);

        Process::assertRan(fn (PendingProcess $p): bool => ! in_array('/usr/bin/prlimit', (array) $p->command, true));
    }

    public function test_an_engine_error_is_reported_with_its_first_lines_and_no_server_paths(): void
    {
        Process::fake(function (PendingProcess $process) {
            file_put_contents($process->path.'/draft.log', "This is pdfTeX\n".$process->path."/draft.tex:3: Undefined control sequence.\nl.3 \\foo\n! Emergency stop.\n");

            return Process::result(exitCode: 1);
        });

        try {
            $this->renderer()->render(DraftFormat::Latex, "\\documentclass{article}\n\\begin{document}\n\\foo\n", []);
            $this->fail('Expected a refusal.');
        } catch (DraftRenderFailed $e) {
            $this->assertSame(DraftRenderFailed::RENDER_FAILED, $e->reason);
            $this->assertSame(['draft.tex:3: Undefined control sequence.', '! Emergency stop.'], $e->details['errors']);
            $this->assertStringNotContainsString($this->work, $e->getMessage());
        }

        $this->assertSame([], glob($this->work.'/*') ?: []);
    }

    public function test_a_read_the_kernel_refused_is_reported_in_the_drafts_terms(): void
    {
        // What pdfTeX under Landlock actually prints (staging, TeX Live 2026).
        Process::fake(function (PendingProcess $process) {
            file_put_contents($process->path.'/draft.log', "This is pdfTeX, Version 3.141592653-2.6-1.40.29 (TeX Live 2026)\n entering extended mode\n file:line:error style messages enabled.\n(./draft.tex\nLaTeX2e <2025-11-01>\n");

            return Process::result(output: "(/etc/hostname\nf)/opt/toolchain/texlive/bin/x86_64-linux/pdflatex: /etc/hostname: Permission denied\n", exitCode: 1);
        });

        try {
            $this->renderer()->render(DraftFormat::Latex, '\\input{/etc/hostname}', []);
            $this->fail('Expected a refusal.');
        } catch (DraftRenderFailed $e) {
            $this->assertSame(DraftRenderFailed::RENDER_FAILED, $e->reason);
            $this->assertSame(
                ['Reading /etc/hostname is not allowed: a draft can use only its own text and the installed TeX packages.'],
                $e->details['errors'],
            );
            $this->assertStringContainsString('Reading /etc/hostname is not allowed', $e->getMessage());
            $this->assertStringNotContainsString('/opt/toolchain', $e->getMessage());
        }
    }

    public function test_formats_are_offered_only_where_the_kernel_applies_the_rules_and_the_probe_is_cached(): void
    {
        $probes = 0;
        Process::fake(function () use (&$probes) {
            $probes++;

            return Process::result(errorOutput: "setpriv: landlock_create_ruleset failed: Function not implemented\n", exitCode: 1);
        });

        $this->assertFalse($this->renderer()->supports(DraftFormat::Latex));
        $this->assertFalse($this->renderer()->supports(DraftFormat::Markdown));
        $this->assertSame(1, $probes, 'One probe, then the cached answer.');

        cache()->flush();
        Process::fake();
        $this->assertTrue($this->renderer()->supports(DraftFormat::Latex));
    }

    public function test_output_that_is_not_a_pdf_or_is_too_large_is_refused(): void
    {
        Process::fake(function (PendingProcess $process) {
            file_put_contents($process->path.'/draft.pdf', '<html>');

            return Process::result();
        });

        $this->assertRefused(DraftRenderFailed::OUTPUT_INVALID, fn () => $this->renderer()->render(DraftFormat::Latex, 'x', []));

        config(['esign.drafting.max_output_bytes' => 4]);
        Process::fake(function (PendingProcess $process) {
            file_put_contents($process->path.'/draft.pdf', '%PDF-1.7 big');

            return Process::result();
        });

        $this->assertRefused(DraftRenderFailed::OUTPUT_INVALID, fn () => $this->renderer()->render(DraftFormat::Latex, 'x', []));
    }

    public function test_nothing_renders_without_setpriv_or_where_the_kernel_refuses_the_rules(): void
    {
        Process::fake();
        config(['esign.drafting.binaries.setpriv' => '/nonexistent/setpriv']);

        $this->assertFalse($this->renderer()->supports(DraftFormat::Latex));
        $this->assertRefused(DraftRenderFailed::ENGINE_UNAVAILABLE, fn () => $this->renderer()->render(DraftFormat::Latex, 'x', []));
        Process::assertNothingRan();

        config(['esign.drafting.binaries.setpriv' => $this->setpriv]);
        Process::fake(fn () => Process::result(errorOutput: "setpriv: landlock_create_ruleset failed: Function not implemented\n", exitCode: 1));

        $this->assertRefused(DraftRenderFailed::ENGINE_UNAVAILABLE, fn () => $this->renderer()->render(DraftFormat::Latex, 'x', []));
        $this->assertFalse($this->renderer()->confinesFiles());
    }

    public function test_a_self_contained_install_is_readable_from_its_root_and_a_distribution_one_from_its_bin(): void
    {
        $root = sys_get_temp_dir().'/esign-texlive-'.bin2hex(random_bytes(4));
        mkdir($root.'/bin/x86_64-linux', 0700, true);
        touch($root.'/bin/x86_64-linux/pdftex');
        symlink('pdftex', $root.'/bin/x86_64-linux/pdflatex');

        try {
            $real = (string) realpath($root);
            $this->assertSame([$real.'/bin/x86_64-linux', $real], DraftSandbox::installTree($root.'/bin/x86_64-linux/pdflatex'));
            $this->assertSame([(string) realpath('/usr/bin')], DraftSandbox::installTree('/usr/bin/env'), 'Never all of /usr.');
            $this->assertSame([], DraftSandbox::installTree('/nonexistent/pdflatex'));
        } finally {
            @unlink($root.'/bin/x86_64-linux/pdflatex');
            @unlink($root.'/bin/x86_64-linux/pdftex');
            @rmdir($root.'/bin/x86_64-linux');
            @rmdir($root.'/bin');
            @rmdir($root);
        }
    }

    public function test_switched_off_or_missing_engines_render_nothing(): void
    {
        Process::fake();

        config(['esign.drafting.enabled' => false]);
        $this->assertFalse($this->renderer()->supports(DraftFormat::Latex));
        $this->assertRefused(DraftRenderFailed::ENGINE_UNAVAILABLE, fn () => $this->renderer()->render(DraftFormat::Latex, 'x', []));

        config(['esign.drafting.enabled' => true, 'esign.drafting.binaries.pdflatex' => '/nonexistent/pdflatex']);
        $this->assertFalse($this->renderer()->supports(DraftFormat::Markdown), 'Pandoc needs pdfTeX for its PDF.');
        $this->assertRefused(DraftRenderFailed::ENGINE_UNAVAILABLE, fn () => $this->renderer()->render(DraftFormat::Markdown, 'x', []));

        config(['esign.drafting.binaries.pdflatex' => 'pdflatex']);
        $this->assertFalse($this->renderer()->supports(DraftFormat::Latex), 'A bare name is never looked up on PATH.');

        Process::assertNothingRan();
    }

    public function test_variables_and_size_are_checked_before_anything_runs(): void
    {
        Process::fake();
        config(['esign.drafting.max_source_bytes' => 10]);

        $this->assertRefused(DraftRenderFailed::SOURCE_TOO_LARGE, fn () => $this->renderer()->render(DraftFormat::Latex, str_repeat('x', 11), []));

        config(['esign.drafting.max_source_bytes' => 1000]);
        $this->assertRefused(DraftRenderFailed::VARIABLES_MISSING, fn () => $this->renderer()->render(DraftFormat::Latex, '{{ a }}', []));

        Process::assertNothingRan();
    }

    public function test_the_engines_command_reports_without_rendering(): void
    {
        $this->artisan('esign:drafting:engines')
            ->expectsOutputToContain('Drafting is switched on.')
            ->expectsOutputToContain('confined by Landlock')
            ->expectsOutputToContain('File sizes written by an engine are capped by prlimit.')
            ->assertSuccessful();
    }

    private function renderer(): DraftRenderer
    {
        return $this->app->make(DraftRenderer::class);
    }

    /**
     * The setpriv rules: every right Landlock's first ABI knows is handled, the render directory is
     * the only place granted any write, and nothing above it is readable but the engine's own
     * directory and the system paths.
     *
     * @param  list<string>  $argv
     */
    private function assertConfinedTo(array $argv, string $dir, string $engine): void
    {
        $at = array_search($this->setpriv, $argv, true);
        $this->assertIsInt($at);
        $this->assertSame(['--landlock-access', 'fs:execute,write-file,read-file,read-dir,remove-dir,remove-file,make-char,make-dir,make-reg,make-sock,make-fifo,make-block,make-sym'], array_slice($argv, $at + 1, 2));

        $end = array_search('--', array_slice($argv, $at, preserve_keys: true), true);
        $this->assertIsInt($end);
        $this->assertSame($engine, $argv[$end + 1], 'The engine runs directly under setpriv.');

        $rules = [];
        for ($i = $at + 3; $i < $end; $i += 2) {
            $this->assertSame('--landlock-rule', $argv[$i]);
            [, $access, $path] = explode(':', $argv[$i + 1], 3);
            $rules[$path] = $access;
        }

        $writable = array_keys(array_filter($rules, static fn (string $a): bool => str_contains($a, 'write')));
        $this->assertSame(['/dev/null', $dir], $writable, 'The render directory is the only writable directory.');
        $this->assertSame('read-file,write-file', $rules['/dev/null']);

        $allowed = ['/usr/bin', '/usr/lib', '/usr/lib64', '/usr/share', '/etc/ld.so.cache', '/etc/texmf', '/var/lib/texmf', '/dev/null', (string) realpath(dirname($engine)), $dir];
        foreach (array_keys($rules) as $path) {
            $this->assertContains($path, $allowed, 'Unexpected readable path '.$path);
        }
        $this->assertArrayNotHasKey('/', $rules);
        $this->assertArrayNotHasKey(base_path(), $rules);
    }

    private function assertRefused(string $reason, callable $render): void
    {
        try {
            $render();
            $this->fail('Expected '.$reason.'.');
        } catch (DraftRenderFailed $e) {
            $this->assertSame($reason, $e->reason);
        }
    }
}

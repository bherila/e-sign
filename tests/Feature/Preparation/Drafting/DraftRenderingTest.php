<?php

declare(strict_types=1);

namespace Tests\Feature\Preparation\Drafting;

use App\Domain\Preparation\Drafting\DraftFormat;
use App\Domain\Preparation\Drafting\DraftRenderer;
use App\Domain\Preparation\Drafting\DraftRenderFailed;
use Tests\TestCase;

/**
 * The real engines, where they are installed: what the sandbox is for. Skipped where they are
 * not, which is most CI runners; a deployment that switches drafting on can run this file to
 * see its own installation confine them.
 */
final class DraftRenderingTest extends TestCase
{
    private string $work;

    private string $outside;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['/usr/bin/pdflatex', '/usr/bin/pandoc', '/usr/bin/env', '/usr/bin/setpriv'] as $binary) {
            if (! is_executable($binary)) {
                $this->markTestSkipped($binary.' is not installed.');
            }
        }

        $this->work = sys_get_temp_dir().'/esign-drafting-real-'.bin2hex(random_bytes(4));
        $this->outside = sys_get_temp_dir().'/esign-drafting-outside-'.bin2hex(random_bytes(4));
        mkdir($this->outside);
        file_put_contents($this->outside.'/secret.tex', 'TOPSECRETVALUE');

        config([
            'esign.drafting.enabled' => true,
            'esign.drafting.work_path' => $this->work,
            'esign.drafting.binaries.pandoc' => '/usr/bin/pandoc',
            'esign.drafting.binaries.pdflatex' => '/usr/bin/pdflatex',
            'esign.drafting.binaries.prlimit' => is_executable('/usr/bin/prlimit') ? '/usr/bin/prlimit' : '',
            'esign.drafting.binaries.setpriv' => '/usr/bin/setpriv',
            'esign.drafting.timeout_seconds' => 20,
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->outside)) {
            array_map('unlink', glob($this->outside.'/*') ?: []);
            @rmdir($this->outside);
            @rmdir($this->work);
        }

        parent::tearDown();
    }

    public function test_latex_with_hostile_values_renders_them_as_text(): void
    {
        $rendered = $this->renderer()->render(
            DraftFormat::Latex,
            "\\documentclass{article}\n\\begin{document}\nClient: {{ client }}\n\\end{document}\n",
            ['client' => '\\input{'.$this->outside.'/secret} }\\end{document} 100% & $x$'],
        );

        $this->assertStringStartsWith('%PDF-', $rendered->bytes);
        $this->assertStringNotContainsString('TOPSECRETVALUE', $this->text($rendered->bytes));
    }

    /**
     * Refused by the kernel, not by kpathsea: TeX Live 2026 ignores `openin_any`, so a read that
     * TeX itself would allow has to fail here. A render that succeeds fails the test, whether or
     * not pdftotext is installed to look inside it.
     */
    public function test_latex_cannot_read_a_file_outside_its_directory(): void
    {
        foreach ([$this->outside.'/secret', '../../'.basename($this->outside).'/secret', '/etc/passwd', base_path('composer.json')] as $path) {
            foreach (['\\input{'.$path.'}', '\\newread\\f\\openin\\f='.$path.' \\read\\f to\\line \\line'] as $read) {
                try {
                    $this->renderer()->render(DraftFormat::Latex, $this->document($read), []);
                    $this->fail('Expected '.$read.' to be refused.');
                } catch (DraftRenderFailed $e) {
                    $this->assertSame(DraftRenderFailed::RENDER_FAILED, $e->reason, $read);
                    // Every target exists, so the only way this read fails is the kernel's denial.
                    $this->assertStringContainsString('is not allowed', $e->getMessage(), $read);
                }
            }
        }
    }

    public function test_the_engines_command_reports_the_confinement_in_force(): void
    {
        $this->artisan('esign:drafting:engines')
            ->expectsOutputToContain('confined by Landlock')
            ->assertSuccessful();
    }

    public function test_latex_cannot_write_outside_its_directory_or_run_a_command(): void
    {
        $written = $this->outside.'/written.tex';
        $ran = $this->outside.'/ran';

        try {
            $this->renderer()->render(
                DraftFormat::Latex,
                $this->document('\\newwrite\\f\\immediate\\openout\\f='.$written.'\\immediate\\write\\f{x}\\immediate\\closeout\\f '
                    .'\\immediate\\write18{touch '.$ran.'}ok'),
                [],
            );
        } catch (DraftRenderFailed) {
            // Refusing the write outright is as good as ignoring it.
        }

        $this->assertFileDoesNotExist($written);
        $this->assertFileDoesNotExist($ran);
    }

    public function test_a_loop_is_stopped_at_the_deadline(): void
    {
        config(['esign.drafting.timeout_seconds' => 2, 'esign.drafting.latex_passes' => 1]);

        try {
            $this->renderer()->render(DraftFormat::Latex, $this->document('\\def\\x{\\x}\\x'), []);
            $this->fail('Expected the deadline.');
        } catch (DraftRenderFailed $e) {
            $this->assertSame(DraftRenderFailed::TIMED_OUT, $e->reason);
        }

        $this->assertSame([], glob($this->work.'/*') ?: [], 'The render directory is removed.');
    }

    public function test_markdown_renders_with_values_and_keeps_raw_latex_as_text(): void
    {
        $rendered = $this->renderer()->render(
            DraftFormat::Markdown,
            "# Services agreement\n\nBetween **{{ client }}** and us.\n\n\\input{".$this->outside."/secret}\n",
            ['client' => '[Acme](https://x.test), *Inc.*'],
        );

        $text = $this->text($rendered->bytes);
        $this->assertStringStartsWith('%PDF-', $rendered->bytes);
        $this->assertStringNotContainsString('TOPSECRETVALUE', $text);

        if ($text !== '') {
            $this->assertStringContainsString('[Acme](https://x.test), *Inc.*', $text);
            $this->assertStringContainsString('\\input{', $text);
        }
    }

    public function test_a_markdown_image_is_neither_fetched_nor_read_from_outside(): void
    {
        $hits = $this->outside.'/hits';
        file_put_contents($this->outside.'/router.php', '<?php file_put_contents('.var_export($hits, true).', $_SERVER["REQUEST_URI"]."\n", FILE_APPEND); return false;');
        copy(base_path('public/favicon.ico'), $this->outside.'/x.png');
        $port = random_int(20_000, 40_000);
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', $this->outside, $this->outside.'/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        usleep(300_000);

        // The server answers and records, so a quiet log below means nothing asked.
        @file_get_contents('http://127.0.0.1:'.$port.'/probe');
        $this->assertSame("/probe\n", @file_get_contents($hits), 'The recording server did not start.');

        try {
            foreach (['http://127.0.0.1:'.$port.'/x.png', $this->outside.'/x.png'] as $image) {
                try {
                    $this->renderer()->render(DraftFormat::Markdown, "# Images\n\n![leak](".$image.")\n", []);
                    $this->fail('Expected '.$image.' to be refused.');
                } catch (DraftRenderFailed $e) {
                    $this->assertSame(DraftRenderFailed::RENDER_FAILED, $e->reason);
                }
            }
        } finally {
            is_resource($server) && proc_terminate($server);
        }

        $this->assertSame("/probe\n", file_get_contents($hits), 'Nothing fetched the image URL.');
    }

    public function test_an_error_in_the_source_names_the_line(): void
    {
        try {
            $this->renderer()->render(DraftFormat::Latex, $this->document('\\undefinedcommand'), []);
            $this->fail('Expected a refusal.');
        } catch (DraftRenderFailed $e) {
            $this->assertSame(DraftRenderFailed::RENDER_FAILED, $e->reason);
            $this->assertStringContainsString('draft.tex:3: Undefined control sequence', $e->getMessage());
            $this->assertStringNotContainsString($this->work, implode("\n", $e->details['errors']));
        }
    }

    private function document(string $body): string
    {
        return "\\documentclass{article}\n\\begin{document}\n".$body."\n\\end{document}\n";
    }

    /** The PDF's text where pdftotext is installed, else empty: the checks that need it skip. */
    private function text(string $pdf): string
    {
        if (! is_executable('/usr/bin/pdftotext')) {
            return '';
        }

        $file = tempnam(sys_get_temp_dir(), 'draft');
        file_put_contents($file, $pdf);
        $text = (string) shell_exec('/usr/bin/pdftotext -layout '.escapeshellarg($file).' -');
        unlink($file);

        return $text;
    }

    private function renderer(): DraftRenderer
    {
        return $this->app->make(DraftRenderer::class);
    }
}

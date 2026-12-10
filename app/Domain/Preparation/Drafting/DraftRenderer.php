<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Process\Factory;
use Throwable;

/**
 * Renders a Markdown or LaTeX draft to PDF with its variables filled in.
 *
 * The order is fixed: size check, substitution (DraftVariables, which refuses a missing or
 * unknown variable before anything runs), engine check, then one sandboxed run (DraftSandbox).
 * What renders is only what is installed: a format whose engine is missing, or drafting
 * switched off, is `engine_unavailable`, never a fallback to something else.
 *
 * The result is bytes and nothing more. Turning them into a document someone can be asked to
 * sign is the caller's job, through the same intake as an upload, so a rendered PDF gets
 * exactly the checks an uploaded one does.
 */
final readonly class DraftRenderer
{
    private const int CONFINEMENT_PROBE_TTL_SECONDS = 300;

    public function __construct(
        private Repository $config,
        private Factory $processes,
        private DraftSandbox $sandbox,
        private Cache $cache,
    ) {}

    /**
     * @param  array<string, string>  $values
     *
     * @throws DraftRenderFailed
     */
    public function render(DraftFormat $format, string $source, array $values): RenderedDraft
    {
        $maxSource = (int) $this->config->get('esign.drafting.max_source_bytes', 262_144);

        if (strlen($source) > $maxSource) {
            throw new DraftRenderFailed(
                'The draft is longer than the '.$maxSource.'-byte limit.',
                DraftRenderFailed::SOURCE_TOO_LARGE,
            );
        }

        if (! mb_check_encoding($source, 'UTF-8')) {
            throw new DraftRenderFailed('The draft is not valid UTF-8 text.', DraftRenderFailed::RENDER_FAILED);
        }

        $filled = DraftVariables::substitute(
            $source,
            $format,
            $values,
            (int) $this->config->get('esign.drafting.max_value_bytes', 4096),
            (int) $this->config->get('esign.drafting.max_expanded_bytes', 1_048_576),
        );

        $engine = $format->engine();
        $this->assertAvailable($engine);

        $pdflatex = [
            'command' => [
                $this->binary(DraftEngine::Pdflatex),
                '-no-shell-escape',
                '-interaction=nonstopmode',
                '-halt-on-error',
                '-file-line-error',
                'draft.tex',
            ],
            'log' => 'draft.log',
            // Twice, so references, page totals and a table of contents are resolved.
            'passes' => max(1, (int) $this->config->get('esign.drafting.latex_passes', 2)),
        ];

        $bytes = match ($engine) {
            // Pandoc writes LaTeX and nothing else; pdfTeX makes the PDF as for a LaTeX draft.
            // Not `pandoc --output=draft.pdf`: producing a PDF itself, Pandoc fetches every image
            // a Markdown source names (a URL, or any path the application can read) before pdfTeX
            // runs, and `--sandbox` does not cover that step. Written as LaTeX, an image is an
            // `\includegraphics` that pdfTeX opens under the same paranoid file rules as any
            // other file, so a URL or a path outside the render directory is an error.
            DraftEngine::Pandoc => $this->sandbox->run('draft.md', $filled, [
                [
                    'command' => [
                        $this->binary(DraftEngine::Pandoc),
                        '--sandbox',
                        // Raw TeX, raw HTML and `{=latex}` blocks would let the Markdown carry
                        // LaTeX straight through to pdfTeX; with them off it is all text.
                        '--from=markdown-raw_tex-raw_html-raw_attribute',
                        '--to=latex',
                        '--standalone',
                        '--output=draft.tex',
                        'draft.md',
                    ],
                ],
                $pdflatex,
            ], 'draft.pdf'),
            DraftEngine::Pdflatex => $this->sandbox->run('draft.tex', $filled, [$pdflatex], 'draft.pdf'),
        };

        return new RenderedDraft($bytes, $format, $engine);
    }

    /**
     * Whether drafting is switched on and each engine a format needs is installed, with its
     * version line. Nothing is rendered.
     *
     * @return array<string, array{available: bool, binary: string|null, version: string|null}>
     */
    public function engines(): array
    {
        $engines = [];

        foreach (DraftEngine::cases() as $engine) {
            $binary = $this->binary($engine);
            $version = $binary === null ? null : $this->version($binary, $engine);

            $engines[$engine->value] = [
                'available' => $version !== null,
                'binary' => $binary,
                'version' => $version,
            ];
        }

        return $engines;
    }

    public function enabled(): bool
    {
        return (bool) $this->config->get('esign.drafting.enabled', false);
    }

    /**
     * Whether a format can be rendered here now.
     */
    public function supports(DraftFormat $format): bool
    {
        if (! $this->enabled() || ! $this->sandbox->canConfine()) {
            return false;
        }

        foreach ($format->engine()->requires() as $engine) {
            $binary = $this->binary($engine);

            if ($binary === null || ! is_file($binary) || ! is_executable($binary)) {
                return false;
            }
        }

        // Last, so a deployment with drafting off or engines missing runs nothing. Cached: the
        // compose page asks on every load, and a kernel does not gain or lose Landlock between.
        return $this->cache->remember(
            'esign:drafting:confines-files',
            self::CONFINEMENT_PROBE_TTL_SECONDS,
            fn (): bool => $this->sandbox->probeConfinement(),
        );
    }

    /** Whether this kernel applies the sandbox's Landlock rules. Runs `setpriv` now; renders nothing. */
    public function confinesFiles(): bool
    {
        return $this->sandbox->probeConfinement();
    }

    public function capsFileSize(): bool
    {
        return $this->sandbox->capsFileSize();
    }

    /**
     * @throws DraftRenderFailed
     */
    private function assertAvailable(DraftEngine $engine): void
    {
        if (! $this->enabled()) {
            throw new DraftRenderFailed(
                'Drafting is switched off on this deployment (ESIGN_DRAFTING_ENABLED).',
                DraftRenderFailed::ENGINE_UNAVAILABLE,
            );
        }

        foreach ($engine->requires() as $required) {
            $binary = $this->binary($required);

            if ($binary === null || ! is_file($binary) || ! is_executable($binary)) {
                throw new DraftRenderFailed(
                    ucfirst($required->value).' is not installed on this deployment, so this draft cannot be rendered here.',
                    DraftRenderFailed::ENGINE_UNAVAILABLE,
                    ['engine' => $required->value],
                );
            }
        }
    }

    /** The configured absolute path, or null when unset. A relative name is not looked up on PATH. */
    private function binary(DraftEngine $engine): ?string
    {
        $binary = $this->config->get('esign.drafting.binaries.'.$engine->value);

        return is_string($binary) && str_starts_with($binary, '/') ? $binary : null;
    }

    private function version(string $binary, DraftEngine $engine): ?string
    {
        if (! is_file($binary) || ! is_executable($binary)) {
            return null;
        }

        try {
            $result = $this->processes->timeout(10)->run([$binary, $engine->versionArgument()]);
        } catch (Throwable) {
            return null;
        }

        if ($result->exitCode() !== 0) {
            return null;
        }

        $first = strtok(trim($result->output()), "\n");

        return $first === false ? '' : trim($first);
    }
}

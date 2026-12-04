<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting;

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
    public function __construct(
        private Repository $config,
        private Factory $processes,
        private DraftSandbox $sandbox,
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
        );

        $engine = $format->engine();
        $this->assertAvailable($engine);

        $bytes = match ($engine) {
            DraftEngine::Pandoc => $this->sandbox->run(
                [
                    $this->binary(DraftEngine::Pandoc),
                    '--sandbox',
                    // Raw TeX, raw HTML and `{=latex}` blocks would let the Markdown carry
                    // LaTeX straight through to pdfTeX; with them off it is all text.
                    '--from=markdown-raw_tex-raw_html-raw_attribute',
                    '--pdf-engine='.$this->binary(DraftEngine::Pdflatex),
                    '--pdf-engine-opt=-no-shell-escape',
                    '--output=draft.pdf',
                    'draft.md',
                ],
                'draft.md',
                $filled,
                'draft.pdf',
            ),
            DraftEngine::Pdflatex => $this->sandbox->run(
                [
                    $this->binary(DraftEngine::Pdflatex),
                    '-no-shell-escape',
                    '-interaction=nonstopmode',
                    '-halt-on-error',
                    '-file-line-error',
                    'draft.tex',
                ],
                'draft.tex',
                $filled,
                'draft.pdf',
                'draft.log',
                // Twice, so references, page totals and a table of contents are resolved.
                max(1, (int) $this->config->get('esign.drafting.latex_passes', 2)),
            ),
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
        if (! $this->enabled()) {
            return false;
        }

        foreach ($format->engine()->requires() as $engine) {
            $binary = $this->binary($engine);

            if ($binary === null || ! is_file($binary) || ! is_executable($binary)) {
                return false;
            }
        }

        return true;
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

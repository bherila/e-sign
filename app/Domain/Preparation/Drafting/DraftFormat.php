<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting;

/**
 * The source language of a draft. Each is rendered by exactly one engine (DraftEngine) and
 * escapes substituted values in its own way (DraftEscaper).
 */
enum DraftFormat: string
{
    case Markdown = 'markdown';
    case Latex = 'latex';

    public function engine(): DraftEngine
    {
        return match ($this) {
            self::Markdown => DraftEngine::Pandoc,
            self::Latex => DraftEngine::Pdflatex,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Markdown => 'Markdown',
            self::Latex => 'LaTeX',
        };
    }
}

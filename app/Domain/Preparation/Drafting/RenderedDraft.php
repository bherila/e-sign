<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting;

/**
 * A draft rendered to PDF: the bytes, and what made them.
 */
final readonly class RenderedDraft
{
    public function __construct(
        public string $bytes,
        public DraftFormat $format,
        public DraftEngine $engine,
    ) {}

    public function sha256(): string
    {
        return hash('sha256', $this->bytes);
    }
}

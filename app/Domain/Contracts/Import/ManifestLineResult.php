<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use Throwable;

/**
 * What happened to one line of a manifest: the import's outcome, or why the line was refused.
 * Exactly one of the two is set.
 */
final readonly class ManifestLineResult
{
    /**
     * @param  int  $line  1-based, in the order the manifest gave.
     * @param  array{system: string|null, id: string|null}  $source  As the line named it.
     */
    public function __construct(
        public int $line,
        public array $source,
        public ?ImportOutcome $outcome = null,
        public ?Throwable $error = null,
    ) {}
}

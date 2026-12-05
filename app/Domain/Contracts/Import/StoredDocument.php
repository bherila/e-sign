<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use App\Domain\Contracts\Models\ImportedRecord;

/**
 * An imported PDF's bytes, stored and read back: where they are and their digest.
 */
final readonly class StoredDocument
{
    public function __construct(
        public string $disk,
        public string $path,
        public string $sha256,
        public int $bytes,
    ) {}

    public static function of(ImportedRecord $record): self
    {
        return new self($record->disk, $record->path, $record->sha256, $record->bytes);
    }
}

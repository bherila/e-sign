<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Finalization;

/**
 * One evidence-export member written to a private staging file: where it is, and the digest
 * and length of exactly the bytes written there. See {@see ExportStaging}.
 */
final readonly class StagedMember
{
    public function __construct(
        public string $path,
        public string $sha256,
        public int $bytes,
    ) {}
}

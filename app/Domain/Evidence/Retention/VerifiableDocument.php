<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention;

use App\Domain\Evidence\Contracts\VerifiableDocuments;

/**
 * One document {@see VerifiableDocuments} asks the integrity verifier to re-read: where its bytes are,
 * the SHA-256 recorded when they were stored, and the identifiers a finding names it by.
 *
 * - `kind` — what it is, as findings report it (e.g. `imported_pdf`).
 * - `publicId` — the document's own public id.
 * - `ownerType`/`ownerPublicId` — what it belongs to (e.g. `contract` and the contract's id), in
 *   place of the envelope an artifact finding names.
 */
final readonly class VerifiableDocument
{
    public function __construct(
        public string $kind,
        public string $publicId,
        public string $ownerType,
        public string $ownerPublicId,
        public string $workspacePublicId,
        public string $disk,
        public string $path,
        public string $sha256,
    ) {}
}

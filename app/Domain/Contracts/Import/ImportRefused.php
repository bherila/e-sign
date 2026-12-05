<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use RuntimeException;

/**
 * An import the current state of the workspace says no to. Nothing was written.
 *
 * `reason` is stable and a caller can branch on it:
 *
 * - `not_found` — the contract or upload named does not exist in this workspace, or the upload has
 *   expired or was already used. Indistinguishable on purpose, like every other 404 here.
 * - `import_conflict` — this source system and source id were imported before, as something
 *   different. `details.differences` names what differs; `details` also names what the first
 *   import created.
 * - `contract_has_original` — an original was named for a contract that already has one.
 * - `upload_state` — the upload has already received its file.
 * - `stored_document_mismatch` — the workspace already holds an object under this document's
 *   digest and its bytes no longer hash to it. It is left as it is for an operator to restore.
 */
final class ImportRefused extends RuntimeException
{
    public const NOT_FOUND = 'not_found';

    public const CONFLICT = 'import_conflict';

    public const HAS_ORIGINAL = 'contract_has_original';

    public const UPLOAD_STATE = 'upload_state';

    public const STORED_MISMATCH = 'stored_document_mismatch';

    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(public readonly string $reason, string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    public static function notFound(string $what, string $message): self
    {
        return new self(self::NOT_FOUND, $message, ['resource' => $what]);
    }
}

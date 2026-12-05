<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Enums;

/**
 * What comparing an imported document with the digest its source system gave found.
 *
 * The comparison is of the bytes received against the source's own digest, nothing more. It says
 * whether the file is the one the source system holds; it says nothing about the signatures in
 * it, which are never validated here.
 */
enum SourceVerification: string
{
    /** The source's digest equals ours, computed over the bytes received. */
    case Matched = 'matched';

    /** The source gave a digest and the bytes received do not have it. Kept, and shown as such. */
    case Mismatched = 'mismatched';

    /** The source gave no digest, so there is nothing to compare. */
    case Unverifiable = 'unverifiable';

    public function label(): string
    {
        return match ($this) {
            self::Matched => 'Matches the source hash',
            self::Mismatched => 'Does not match the source hash',
            self::Unverifiable => 'No source hash to check',
        };
    }
}

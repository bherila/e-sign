<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Retention\Exceptions;

use RuntimeException;

/**
 * A retention or restore operation refused to proceed because its preconditions were not
 * met — a policy that is not configured, a manifest that is not there, a drill guard that
 * is not set.
 *
 * Separate from {@see LegalHoldActive} because the two mean different things to an
 * operator: a hold is a decision somebody made about this envelope, and this is the tooling
 * saying it has not been told enough to act safely.
 */
final class RetentionRefused extends RuntimeException
{
    /**
     * A hold arrived after the blob purge had committed to destroying the envelope's bytes.
     *
     * Refused rather than placed, because a hold that was placed would read as "this agreement is
     * preserved", and it is not: the purge recorded its decision before deleting anything, and from
     * then on it finishes even across a crash. Saying so, with the time the decision was made, is
     * the only answer that is true. The `artifacts` rows, digests included, are kept either way.
     */
    public static function destructionBegun(string $publicId, ?string $decidedAt): self
    {
        return new self(sprintf(
            'Envelope %s cannot be preserved: its bytes have been committed to destruction by the blob '
            .'purge since %s, and some or all of them may already be gone. No hold was placed, because '
            .'it could not keep what it would promise to. The artifact records, digests included, are '
            .'kept; recover the documents from an independently administered backup if they are needed.',
            $publicId,
            $decidedAt ?? 'an unrecorded time',
        ));
    }
}

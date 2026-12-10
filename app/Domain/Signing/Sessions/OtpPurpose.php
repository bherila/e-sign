<?php

declare(strict_types=1);

namespace App\Domain\Signing\Sessions;

/**
 * Which flow asked for a one-time code.
 *
 * Three flows send codes to the same mailbox, and a code issued for one must not be
 * presentable to another. The legacy resolver's code stands in for the invitation
 * credential the caller does not have; the session-start code is an extra check on top of a
 * credential they already presented; the spent-link code stands in for a credential the
 * caller presented once and has used up. Letting them be interchangeable would make the
 * weakest of them the effective bar for all.
 */
enum OtpPurpose: string
{
    /** Exchanging an invitation credential for a session, when OTP is required. */
    case SessionStart = 'session_start';

    /** The compatibility `/signing/{recipientPublicId}` resolver, which has no credential. */
    case LegacyResolve = 'legacy_resolve';

    /**
     * Re-verifying the mailbox from an invitation link that has already been spent, so the
     * signer can carry on in another browser (`SpentLinkReverification`).
     */
    case SpentLinkReverify = 'spent_link_reverify';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}

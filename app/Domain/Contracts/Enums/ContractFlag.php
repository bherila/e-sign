<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Enums;

/**
 * Something about a contract's history a person should look at.
 *
 * Messy histories are flagged, not refused. Neither flag can arise yet — every contract this
 * release creates starts from an original signed here — but the vocabulary and the storage
 * (`contracts.flags`, a JSON object keyed by these values, each with the reason it was raised)
 * are fixed now so import can raise them without a migration.
 */
enum ContractFlag: string
{
    /** The first instrument on file is not an original. Cleared when one is attached. */
    case OriginalNotOnFile = 'original_not_on_file';

    /** An impossible ordering, such as an amendment effective after a termination took effect. */
    case HistoryNeedsReview = 'history_needs_review';
}

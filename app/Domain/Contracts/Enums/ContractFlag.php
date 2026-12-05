<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Enums;

/**
 * Something about a contract's history a person should look at.
 *
 * Messy histories are flagged, not refused. Stored in `contracts.flags`, a JSON object keyed by
 * these values, each with the reason it was raised and when. Raised and cleared by
 * `History\HistoryFlags` whenever a contract's history or terms change: an import, an envelope
 * attached on completion, a recorded notice, a move, or terms recorded on an instrument.
 */
enum ContractFlag: string
{
    /** The first instrument on file is not an original. Cleared when one is attached. */
    case OriginalNotOnFile = 'original_not_on_file';

    /** An impossible ordering, such as an amendment effective after a termination took effect. */
    case HistoryNeedsReview = 'history_needs_review';

    /** Every instrument was moved to another contract. The contract is kept, never deleted. */
    case NoDocuments = 'no_documents';
}

<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Enums;

/**
 * Where an instrument's executed document comes from. Exactly one per instrument.
 *
 * - `envelope`: a completed envelope signed here, by reference (`contract_instruments.envelope_id`).
 * - `imported`: an agreement executed somewhere else and kept byte-for-byte
 *   (`contract_instruments.imported_record_id`, an `ImportedRecord`). Always labelled
 *   "Imported — not executed here".
 * - `recorded`: a notice nobody signed — a termination, a non-renewal notice or another notice
 *   that was given, recorded with its effective date and a reason. The letter itself, when there
 *   is one, is kept the way an imported document is (`imported_record_id`, optional here).
 *   Labelled "Recorded — not signed".
 */
enum InstrumentSource: string
{
    case Envelope = 'envelope';
    case Imported = 'imported';
    case Recorded = 'recorded';

    /** Whether the instrument's dates are calendar days someone stated, rather than an instant. */
    public function hasStatedDates(): bool
    {
        return $this !== self::Envelope;
    }
}

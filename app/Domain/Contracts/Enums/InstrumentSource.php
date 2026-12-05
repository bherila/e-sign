<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Enums;

/**
 * Where an instrument's executed document comes from. Exactly one per instrument.
 *
 * - `envelope`: a completed envelope signed here, by reference (`contract_instruments.envelope_id`).
 * - `imported`: an agreement executed somewhere else and kept byte-for-byte. Nothing creates one
 *   yet; import adds its own reference column beside `envelope_id` and is always labelled
 *   "Imported — not executed here".
 */
enum InstrumentSource: string
{
    case Envelope = 'envelope';
    case Imported = 'imported';
}

<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Enums;

/**
 * What one executed document does to a contract.
 *
 * Every completed envelope is recorded as an `original` today. The other kinds are part of the
 * model now so the column and the API vocabulary do not change when import and envelopes sent
 * against an existing contract arrive. An `amendment` with `restates` set supersedes all earlier
 * terms; that flag lives on the instrument, not in this enum.
 */
enum InstrumentKind: string
{
    case Original = 'original';
    case Amendment = 'amendment';
    case Renewal = 'renewal';
    case Termination = 'termination';
    case NonRenewalNotice = 'non_renewal_notice';
    case Notice = 'notice';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Original => 'Original',
            self::Amendment => 'Amendment',
            self::Renewal => 'Renewal',
            self::Termination => 'Termination',
            self::NonRenewalNotice => 'Non-renewal notice',
            self::Notice => 'Notice',
            self::Other => 'Other',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Enums;

/**
 * What one executed document does to a contract.
 *
 * A completed envelope is recorded as an `original` unless it was sent against an existing contract,
 * when it is the kind it was sent as; an import may be any kind; a recorded notice is a
 * `termination`, `non_renewal_notice` or `notice`. An `amendment` with `restates` set
 * supersedes all earlier terms; that flag lives on the instrument, not in this enum.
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

    /** The kinds an envelope may be sent as against an existing contract: anything but an original. */
    public const SENDABLE_AGAINST = [
        self::Amendment,
        self::Renewal,
        self::Termination,
        self::NonRenewalNotice,
        self::Notice,
        self::Other,
    ];

    /** The kinds a notice nobody signed may be recorded as. */
    public const RECORDABLE = [self::Termination, self::NonRenewalNotice, self::Notice];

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

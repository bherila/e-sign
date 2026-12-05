<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Enums;

use App\Domain\Contracts\Terms\TermDate;
use InvalidArgumentException;

/**
 * One contract term, and how its value is written down.
 *
 * Every value is stored as canonical text in `contract_terms.value` and NULL is a value of its
 * own ("no fixed end", "no notice period"), distinct from a field that was never set on an
 * instrument. Dates are calendar dates (`Y-m-d`), never instants.
 *
 * - `effective_date` — the first day the contract is in force.
 * - `term_end` — the **last** day of the current term. NULL means no fixed end (evergreen).
 * - `auto_renew` — whether the term renews by itself at its end.
 * - `renewal_term_months` — how long each renewal runs, in whole months (1–120). Months rather
 *   than an ISO-8601 period: it is what agreements say ("successive one-year terms" is 12), it
 *   compares and validates as an integer, and a renewal measured in days or weeks is rare enough
 *   that it is not worth a second unit.
 * - `notice_period_days` — how many days before a term end notice of non-renewal must be given.
 * - `termination_effective_date` — the first day a terminated contract is no longer in force.
 *   Only a `termination` instrument may carry it.
 */
enum TermField: string
{
    case EffectiveDate = 'effective_date';
    case TermEnd = 'term_end';
    case AutoRenew = 'auto_renew';
    case RenewalTermMonths = 'renewal_term_months';
    case NoticePeriodDays = 'notice_period_days';
    case TerminationEffectiveDate = 'termination_effective_date';

    public const MAX_RENEWAL_TERM_MONTHS = 120;

    public const MAX_NOTICE_PERIOD_DAYS = 3650;

    public function label(): string
    {
        return match ($this) {
            self::EffectiveDate => 'Effective date',
            self::TermEnd => 'Term end',
            self::AutoRenew => 'Auto-renew',
            self::RenewalTermMonths => 'Renewal term (months)',
            self::NoticePeriodDays => 'Notice period (days)',
            self::TerminationEffectiveDate => 'Termination effective date',
        };
    }

    public function isDate(): bool
    {
        return in_array($this, [self::EffectiveDate, self::TermEnd, self::TerminationEffectiveDate], true);
    }

    /** Whether an instrument of this kind may carry the field. */
    public function allowedOn(InstrumentKind $kind): bool
    {
        return $this !== self::TerminationEffectiveDate || $kind === InstrumentKind::Termination;
    }

    /**
     * The canonical stored text for an untrusted value.
     *
     * Dates accept `Y-m-d` only; `auto_renew` a boolean or `true`/`false`/`1`/`0`; the counts an
     * integer or a string of digits inside their range. NULL stays NULL.
     *
     * @throws InvalidArgumentException naming what is wrong, in a sentence a caller can show.
     */
    public function normalise(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($this->isDate()) {
            if (! is_string($value) || ($date = TermDate::tryParse($value)) === null) {
                throw new InvalidArgumentException($this->label().' must be a date written as YYYY-MM-DD.');
            }

            return $date->value;
        }

        if ($this === self::AutoRenew) {
            return match (true) {
                $value === true, $value === 1, $value === '1', $value === 'true' => '1',
                $value === false, $value === 0, $value === '0', $value === 'false' => '0',
                default => throw new InvalidArgumentException('Auto-renew must be true or false.'),
            };
        }

        $max = $this === self::RenewalTermMonths ? self::MAX_RENEWAL_TERM_MONTHS : self::MAX_NOTICE_PERIOD_DAYS;
        $min = $this === self::RenewalTermMonths ? 1 : 0;

        if (is_string($value) && preg_match('/^\d{1,5}$/D', $value) === 1) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException(sprintf('%s must be a whole number from %d to %d.', $this->label(), $min, $max));
        }

        return (string) $value;
    }

    /**
     * A stored value as JSON: a `Y-m-d` string, a boolean, an integer, or null.
     */
    public function present(?string $stored): string|bool|int|null
    {
        if ($stored === null) {
            return null;
        }

        return match (true) {
            $this->isDate() => $stored,
            $this === self::AutoRenew => $stored === '1',
            default => (int) $stored,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $field): string => $field->value, self::cases());
    }
}

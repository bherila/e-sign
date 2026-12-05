<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use Stringable;

/**
 * A calendar date, as contract terms use them: no time of day and no time zone.
 *
 * Held as its `Y-m-d` text, which is also how it is stored and how it compares — two of these
 * order the same way as their strings, because the year is always four digits. Arithmetic goes
 * through a UTC midnight, where no day is ever 23 or 25 hours long.
 */
final readonly class TermDate implements Stringable
{
    private function __construct(public string $value) {}

    /**
     * @throws InvalidArgumentException for anything that is not a real `Y-m-d` date between
     *                                  1900 and 2999.
     */
    public static function parse(string $value): self
    {
        return self::tryParse($value) ?? throw new InvalidArgumentException('Not a date written as YYYY-MM-DD: '.$value);
    }

    public static function tryParse(?string $value): ?self
    {
        if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts) !== 1) {
            return null;
        }

        [$year, $month, $day] = [(int) $parts[1], (int) $parts[2], (int) $parts[3]];

        if ($year < 1900 || $year > 2999 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return new self($value);
    }

    /** The calendar date an instant falls on, in the given zone. */
    public static function fromInstant(DateTimeInterface $at, string $timezone): self
    {
        return new self(CarbonImmutable::instance($at)->setTimezone(new DateTimeZone($timezone))->format('Y-m-d'));
    }

    public function addDays(int $days): self
    {
        return new self($this->midnight()->addDays($days)->format('Y-m-d'));
    }

    public function subDays(int $days): self
    {
        return $this->addDays(-$days);
    }

    /** Calendar months, clamped to the end of a shorter month (31 January + 1 = 28 or 29 February). */
    public function addMonths(int $months): self
    {
        return new self($this->midnight()->addMonthsNoOverflow($months)->format('Y-m-d'));
    }

    public function isBefore(self $other): bool
    {
        return $this->value < $other->value;
    }

    public function isAfter(self $other): bool
    {
        return $this->value > $other->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    /** Midnight UTC at the start of this date, for a `dateTime` column such as `contracts.ended_at`. */
    public function midnight(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $this->value, 'UTC')
            ?: throw new InvalidArgumentException('Not a date: '.$this->value);
    }

    public function __toString(): string
    {
        return $this->value;
    }
}

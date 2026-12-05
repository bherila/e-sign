<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use App\Domain\Contracts\Enums\TermField;

/**
 * The terms in force once every instrument has been folded in, and which instrument set each.
 *
 * Built by {@see TermsFold}. A field never set by any instrument (or reset by a restating
 * amendment and not set again) is absent: {@see has()} is false and its value is null.
 */
final readonly class EffectiveTerms
{
    /**
     * @param  array<string, string|null>  $values  Canonical stored text, keyed by field.
     * @param  array<string, string>  $sources  The public id of the instrument that set each field.
     */
    public function __construct(
        public array $values = [],
        public array $sources = [],
    ) {}

    /** No instrument carries any term that is still in force. */
    public function isEmpty(): bool
    {
        return array_filter($this->values, static fn (?string $value): bool => $value !== null) === [];
    }

    public function has(TermField $field): bool
    {
        return array_key_exists($field->value, $this->values);
    }

    public function raw(TermField $field): ?string
    {
        return $this->values[$field->value] ?? null;
    }

    public function sourceOf(TermField $field): ?string
    {
        return $this->sources[$field->value] ?? null;
    }

    public function effectiveDate(): ?TermDate
    {
        return TermDate::tryParse($this->raw(TermField::EffectiveDate));
    }

    public function termEnd(): ?TermDate
    {
        return TermDate::tryParse($this->raw(TermField::TermEnd));
    }

    public function autoRenew(): bool
    {
        return $this->raw(TermField::AutoRenew) === '1';
    }

    public function renewalTermMonths(): ?int
    {
        $value = $this->raw(TermField::RenewalTermMonths);

        return $value === null ? null : (int) $value;
    }

    public function noticePeriodDays(): ?int
    {
        $value = $this->raw(TermField::NoticePeriodDays);

        return $value === null ? null : (int) $value;
    }

    public function terminationEffectiveDate(): ?TermDate
    {
        return TermDate::tryParse($this->raw(TermField::TerminationEffectiveDate));
    }

    /**
     * Every field, presented for JSON, each with the instrument that set it.
     *
     * @return array<string, array{value: string|bool|int|null, instrument_id: string|null}>
     */
    public function toArray(): array
    {
        $out = [];

        foreach (TermField::cases() as $field) {
            $out[$field->value] = [
                'value' => $field->present($this->raw($field)),
                'instrument_id' => $this->sourceOf($field),
            ];
        }

        return $out;
    }

    /**
     * The values alone, presented for JSON.
     *
     * @return array<string, string|bool|int|null>
     */
    public function valuesForJson(): array
    {
        $out = [];

        foreach (TermField::cases() as $field) {
            $out[$field->value] = $field->present($this->raw($field));
        }

        return $out;
    }
}

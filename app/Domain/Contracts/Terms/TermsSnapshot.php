<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractTerm;

/**
 * A contract's instruments and term entries, read from the database into the plain values the
 * fold and the calculator take.
 */
final readonly class TermsSnapshot
{
    /**
     * @param  list<InstrumentTerms>  $instruments
     */
    private function __construct(public array $instruments) {}

    /**
     * @param  iterable<ContractInstrument>  $instruments
     * @param  iterable<ContractTerm>  $entries  In any order; the latest per instrument and field wins by id.
     */
    public static function of(iterable $instruments, iterable $entries, string $timezone): self
    {
        $latest = [];

        foreach ($entries as $entry) {
            $current = $latest[$entry->instrument_id][$entry->field] ?? null;

            if ($current === null || (int) $entry->id > (int) $current->id) {
                $latest[$entry->instrument_id][$entry->field] = $entry;
            }
        }

        $out = [];

        foreach ($instruments as $instrument) {
            $terms = [];

            foreach ($latest[$instrument->getKey()] ?? [] as $field => $entry) {
                $terms[$field] = $entry->value;
            }

            $out[] = new InstrumentTerms(
                instrumentId: $instrument->public_id,
                sequence: $instrument->sequence,
                kind: $instrument->kind,
                restates: $instrument->restates,
                terms: $terms,
                effectiveDate: self::effectiveDateOf($instrument, $timezone),
            );
        }

        return new self($out);
    }

    public function effectiveTerms(): EffectiveTerms
    {
        return TermsFold::fold($this->instruments);
    }

    /**
     * The effective date of every non-renewal notice in the history.
     *
     * @return list<TermDate>
     */
    public function nonRenewalNotices(): array
    {
        $dates = [];

        foreach ($this->instruments as $instrument) {
            if ($instrument->kind === InstrumentKind::NonRenewalNotice && $instrument->effectiveDate !== null) {
                $dates[] = $instrument->effectiveDate;
            }
        }

        return $dates;
    }

    /**
     * When an instrument took effect, as a calendar date.
     *
     * `effective_at` is a date the document states, stored at midnight UTC, so its UTC date is
     * read back unchanged. Without one, the instrument took effect when it was executed — an
     * instant, so it is read in the contracts zone like every other "today".
     */
    public static function effectiveDateOf(ContractInstrument $instrument, string $timezone): ?TermDate
    {
        if ($instrument->effective_at !== null) {
            return TermDate::fromInstant($instrument->effective_at, 'UTC');
        }

        return $instrument->executed_at !== null ? TermDate::fromInstant($instrument->executed_at, $timezone) : null;
    }
}

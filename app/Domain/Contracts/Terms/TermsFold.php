<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\TermField;

/**
 * Effective terms: the instruments folded together in history order.
 *
 * Pure — no database, no clock — so every rule is pinned by a unit test
 * (tests/Unit/Contracts/TermsFoldTest.php).
 *
 * 1. Instruments are taken in `sequence` order, the order of the contract's history.
 * 2. An instrument with `restates` set first discards every term set before it: a restated
 *    agreement replaces the whole of what it restates, including fields it does not mention.
 * 3. Each instrument's latest entry per field then overrides whatever earlier instruments said
 *    for that field, and only that field. An explicit null overrides too ("no fixed end" on an
 *    amendment ends an earlier term end); a field the instrument never set leaves it alone.
 * 4. `termination_effective_date` counts only from a `termination` instrument. Writing it
 *    anywhere else is refused, so this is a second line, not the rule.
 */
final class TermsFold
{
    /**
     * @param  iterable<InstrumentTerms>  $instruments
     */
    public static function fold(iterable $instruments): EffectiveTerms
    {
        $ordered = [];

        foreach ($instruments as $instrument) {
            $ordered[] = $instrument;
        }

        usort($ordered, static fn (InstrumentTerms $a, InstrumentTerms $b): int => $a->sequence <=> $b->sequence);

        $values = [];
        $sources = [];

        foreach ($ordered as $instrument) {
            if ($instrument->restates) {
                $values = [];
                $sources = [];
            }

            foreach ($instrument->terms as $name => $value) {
                $field = TermField::tryFrom($name);

                if ($field === null) {
                    continue;
                }

                if ($field === TermField::TerminationEffectiveDate && $instrument->kind !== InstrumentKind::Termination) {
                    continue;
                }

                $values[$field->value] = $value;
                $sources[$field->value] = $instrument->instrumentId;
            }
        }

        return new EffectiveTerms($values, $sources);
    }
}

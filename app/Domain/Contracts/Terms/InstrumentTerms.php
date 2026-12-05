<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\TermField;

/**
 * One instrument, as the fold and the status calculator see it: where it sits in the history,
 * what kind it is, and the terms it currently carries.
 *
 * `$terms` holds, per field, the instrument's **latest** entry; a field with no entry is absent
 * from the array, which is different from a field present with a null value.
 */
final readonly class InstrumentTerms
{
    /**
     * @param  array<string, string|null>  $terms  Keyed by {@see TermField} value.
     */
    public function __construct(
        public string $instrumentId,
        public int $sequence,
        public InstrumentKind $kind,
        public bool $restates,
        public array $terms,
        public ?TermDate $effectiveDate = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use App\Domain\Contracts\Enums\TermField;

/**
 * What {@see FieldValueTerms} read from one completed envelope.
 */
final readonly class FieldValueReading
{
    /**
     * @param  array<string, mixed>  $values  By {@see TermField} value, ready for {@see TermsRecorder::set()}.
     * @param  array<string, string>  $fields  The field each value came from, by the same key.
     * @param  list<array{term: string, field_id: string, reason: string, message: string}>  $skipped
     */
    public function __construct(
        public array $values = [],
        public array $fields = [],
        public array $skipped = [],
    ) {}

    /** The envelope carries no term roles at all. */
    public function isEmpty(): bool
    {
        return $this->values === [] && $this->skipped === [];
    }
}

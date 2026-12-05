<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use App\Domain\Contracts\Enums\TermField;
use App\Domain\Preparation\Templates\TermRole;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeFieldValue;
use InvalidArgumentException;

/**
 * The terms a completed envelope's fields say, through the term roles it copied from its template
 * (issue #230, docs/contracts/README.md, "Terms from signed field values").
 *
 * Reads, never writes, and never refuses: a field with a role that holds nothing usable is
 * reported as skipped, with the reason, and the rest are still read. Whether the values read make
 * sense together is {@see TermsRecorder}'s to decide when they are recorded.
 *
 * This module reads Signing's envelope and its stored values directly, as it reads the envelope's
 * recipients and completion; Signing and Preparation never learn that contracts exist. Each role
 * is a {@see TermRole}, Preparation's word for a contract term, and maps onto the
 * {@see TermField} of the same name.
 *
 * How each kind of value is read:
 *
 * - **A date** (`agreement_date`): the `YYYY-MM-DD` the field holds.
 * - **A checkbox**: true or false, as submitted. A checkbox nobody submitted has no value.
 * - **A whole number** (`text`): digits, optionally followed by the unit the term is counted in —
 *   `12`, `12 months` for a renewal term, `30 days` for a notice period. Anything else is
 *   unreadable and skipped.
 */
final readonly class FieldValueTerms
{
    /** The field holds no value: an optional field left empty. */
    public const NO_VALUE = 'no_value';

    /** The value does not read as the term. */
    public const UNREADABLE = 'unreadable';

    /** The role names a field the signed agreement does not have. */
    public const FIELD_ABSENT = 'field_absent';

    /** The sender stated the same term when sending, and that wins. */
    public const EXPLICIT_INPUT = 'explicit_input';

    /** {@see TermsRecorder} refused the term with the others. */
    public const REFUSED = 'refused';

    /** How much of an unreadable value an audit event repeats. */
    private const QUOTE_LENGTH = 60;

    public function read(Envelope $envelope): FieldValueReading
    {
        $roles = $envelope->fieldTermRoles();

        if ($roles->isEmpty()) {
            return new FieldValueReading;
        }

        $schema = $envelope->fieldSchema();

        $stored = EnvelopeFieldValue::query()
            ->where('envelope_id', $envelope->getKey())
            ->whereIn('schema_field_id', array_map('strval', array_keys($roles->roles)))
            ->get()
            ->keyBy('schema_field_id');

        $values = [];
        $fields = [];
        $skipped = [];

        foreach ($roles->roles as $fieldId => $role) {
            $fieldId = (string) $fieldId;
            $term = TermField::from($role->value);
            $field = $schema->field($fieldId);

            if ($field === null || ! $role->accepts($field->type)) {
                $skipped[] = self::skip($term, $fieldId, self::FIELD_ABSENT, sprintf(
                    'The signed agreement has no field "%s" that can carry %s.',
                    $fieldId,
                    $term->label(),
                ));

                continue;
            }

            /** @var EnvelopeFieldValue|null $row */
            $row = $stored->get($fieldId);
            $value = $row?->value;

            if ($value === null || (is_string($value) && trim($value) === '')) {
                $skipped[] = self::skip($term, $fieldId, self::NO_VALUE, sprintf('Field "%s" was left empty.', $fieldId));

                continue;
            }

            $candidate = self::candidate($role, $value);

            try {
                $term->normalise($candidate);
            } catch (InvalidArgumentException $unreadable) {
                $skipped[] = self::skip($term, $fieldId, self::UNREADABLE, sprintf(
                    'Field "%s" holds %s, which does not read as %s: %s',
                    $fieldId,
                    self::quote($value),
                    mb_strtolower($term->label()),
                    $unreadable->getMessage(),
                ));

                continue;
            }

            $values[$term->value] = $candidate;
            $fields[$term->value] = $fieldId;
        }

        return new FieldValueReading($values, $fields, $skipped);
    }

    /**
     * @return array{term: string, field_id: string, reason: string, message: string}
     */
    public static function skip(TermField|string $term, string $fieldId, string $reason, string $message): array
    {
        return [
            'term' => $term instanceof TermField ? $term->value : $term,
            'field_id' => $fieldId,
            'reason' => $reason,
            'message' => $message,
        ];
    }

    /** What {@see TermField::normalise()} is given for a stored value. */
    private static function candidate(TermRole $role, mixed $value): mixed
    {
        if ($role->valueKind() !== 'whole_number' || ! is_string($value)) {
            return $value;
        }

        $text = trim($value);
        $unit = $role === TermRole::RenewalTermMonths ? 'months?' : 'days?';

        if (preg_match('/^(\d{1,5})(?:\s*'.$unit.')?$/iD', $text, $matches) === 1) {
            return (int) $matches[1];
        }

        return $text;
    }

    private static function quote(mixed $value): string
    {
        if (! is_string($value)) {
            return get_debug_type($value);
        }

        $text = mb_strlen($value) > self::QUOTE_LENGTH ? mb_substr($value, 0, self::QUOTE_LENGTH).'…' : $value;

        return '"'.$text.'"';
    }
}

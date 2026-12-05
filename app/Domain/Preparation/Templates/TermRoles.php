<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Templates;

use App\Domain\Preparation\Schema\FieldSchemaDocument;

/**
 * The term roles of a field set: which field's value is which contract term (issue #230).
 *
 * Keyed by field id. A field carries at most one role, and a role is carried by at most one
 * field: two fields both saying "this is the term end" would leave the signed agreement with two
 * answers and nothing to choose between them.
 *
 * Kept beside the field schema rather than inside it. The field schema document is the signing
 * contract — versioned, digest-bound, mirrored by the editor's own validator and exported as
 * evidence — and what a value means for a contract after signing changes none of that: where the
 * field is, who completes it, or what they are shown. So a template version stores its roles in
 * a column of their own, published and frozen with the version, and an envelope copies them at
 * creation as it copies everything else.
 */
final readonly class TermRoles
{
    /**
     * Unchecked: use {@see fromInput()} for anything that did not come from this class.
     *
     * @param  array<string, TermRole>  $roles  By field id.
     */
    public function __construct(public array $roles = []) {}

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Untrusted input, checked against the field set it belongs to.
     *
     * Null and an empty object both mean "no roles". Every problem is reported at once.
     *
     * @throws InvalidTermRolesException
     */
    public static function fromInput(mixed $input, FieldSchemaDocument $schema): self
    {
        if ($input === null || $input === []) {
            return self::none();
        }

        // Not `array_is_list()`: a JSON object whose keys are field ids "0", "1" decodes to the
        // same PHP array as a JSON list, and both are valid field ids. A list sent by mistake
        // still fails below, naming fields "0", "1" that the field set does not have.
        if (! is_array($input)) {
            throw new InvalidTermRolesException([[
                'field_id' => null,
                'code' => 'invalid_term_roles',
                'message' => 'term_roles must be an object mapping a field id to its role, such as {"start_date": "effective_date"}.',
            ]]);
        }

        $problems = [];
        $roles = [];
        $holders = [];

        foreach ($input as $fieldId => $name) {
            $fieldId = (string) $fieldId;
            $field = $schema->field($fieldId);

            if ($field === null) {
                $problems[] = [
                    'field_id' => $fieldId,
                    'code' => 'unknown_field',
                    'message' => sprintf('term_roles names field "%s", which is not in the field set.', $fieldId),
                ];

                continue;
            }

            $role = is_string($name) ? TermRole::tryFrom($name) : null;

            if ($role === null) {
                $problems[] = [
                    'field_id' => $fieldId,
                    'code' => 'unknown_term_role',
                    'message' => sprintf(
                        'Field "%s" has an unknown term role. Use one of %s.',
                        $fieldId,
                        implode(', ', TermRole::values()),
                    ),
                ];

                continue;
            }

            if (! $role->accepts($field->type)) {
                $problems[] = [
                    'field_id' => $fieldId,
                    'code' => 'term_role_field_type',
                    'message' => sprintf(
                        'Field "%s" is a %s field and cannot carry %s: that role needs %s.',
                        $fieldId,
                        $field->type->value,
                        $role->value,
                        $role->needs(),
                    ),
                ];

                continue;
            }

            if (isset($holders[$role->value])) {
                $problems[] = [
                    'field_id' => $fieldId,
                    'code' => 'duplicate_term_role',
                    'message' => sprintf(
                        'Field "%s" and field "%s" both carry %s. A role may be carried by one field only.',
                        $holders[$role->value],
                        $fieldId,
                        $role->value,
                    ),
                ];

                continue;
            }

            $holders[$role->value] = $fieldId;
            $roles[$fieldId] = $role;
        }

        if ($problems !== []) {
            throw new InvalidTermRolesException($problems);
        }

        return new self(self::inSchemaOrder($roles, $schema));
    }

    /**
     * What a column holds, read leniently: it was validated when it was written, and a value this
     * release does not know is ignored rather than failing the read.
     */
    public static function fromStored(mixed $stored): self
    {
        if (! is_array($stored)) {
            return self::none();
        }

        $roles = [];

        foreach ($stored as $fieldId => $name) {
            $role = is_string($name) ? TermRole::tryFrom($name) : null;

            if ($role !== null) {
                $roles[(string) $fieldId] = $role;
            }
        }

        return new self($roles);
    }

    /**
     * The roles that still fit a changed field set: those whose field is still there and can
     * still carry its role. The roles left out are returned beside it, by field id.
     *
     * @return array{0: self, 1: array<string, string>}
     */
    public function keptFor(FieldSchemaDocument $schema): array
    {
        $kept = [];
        $dropped = [];

        foreach ($this->roles as $fieldId => $role) {
            // PHP turns a numeric string key ("123") into an integer.
            $fieldId = (string) $fieldId;
            $field = $schema->field($fieldId);

            if ($field !== null && $role->accepts($field->type)) {
                $kept[$fieldId] = $role;
            } else {
                $dropped[$fieldId] = $role->value;
            }
        }

        return [new self(self::inSchemaOrder($kept, $schema)), $dropped];
    }

    public function isEmpty(): bool
    {
        return $this->roles === [];
    }

    public function roleOf(string $fieldId): ?TermRole
    {
        return $this->roles[$fieldId] ?? null;
    }

    /**
     * Field id to role value.
     *
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return array_map(static fn (TermRole $role): string => $role->value, $this->roles);
    }

    /** What a JSON column stores: null for none, so an untouched version reads as it always did. */
    public function toStored(): ?array
    {
        return $this->isEmpty() ? null : $this->toArray();
    }

    /** For a JSON response: always an object, `{}` when there are none. */
    public function toJson(): object
    {
        return (object) $this->toArray();
    }

    public function equals(self $other): bool
    {
        $mine = $this->toArray();
        $theirs = $other->toArray();
        ksort($mine);
        ksort($theirs);

        return $mine === $theirs;
    }

    /**
     * @param  array<string, TermRole>  $roles
     * @return array<string, TermRole>
     */
    private static function inSchemaOrder(array $roles, FieldSchemaDocument $schema): array
    {
        $ordered = [];

        foreach ($schema->fields as $field) {
            if (isset($roles[$field->id])) {
                $ordered[$field->id] = $roles[$field->id];
            }
        }

        return $ordered;
    }
}

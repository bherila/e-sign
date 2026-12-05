<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Templates;

use App\Domain\Preparation\Schema\InvalidFieldSchemaException;
use RuntimeException;

/**
 * A version's term roles cannot be stored: every problem at once, each naming the field.
 *
 * Separate from {@see InvalidFieldSchemaException} on purpose.
 * Term roles are not part of the field schema document — its codes are a published contract,
 * mirrored in the editor's own validator — so their problems carry codes of their own:
 *
 * | Code | When |
 * |---|---|
 * | `invalid_term_roles` | `term_roles` is not an object of field id to role |
 * | `unknown_field` | the field id is not in the field set |
 * | `unknown_term_role` | the role is not one of {@see TermRole} |
 * | `term_role_field_type` | the field's type cannot carry the role ({@see TermRole::fieldTypes()}) |
 * | `duplicate_term_role` | a second field carries a role another field already has |
 */
final class InvalidTermRolesException extends RuntimeException
{
    /**
     * @param  list<array{field_id: string|null, code: string, message: string}>  $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', array_map(static fn (array $problem): string => $problem['message'], $problems)));
    }

    /**
     * Keyed the way a Laravel 422 keys its errors: `term_roles.<field id>`, or `term_roles`.
     *
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        $errors = [];

        foreach ($this->problems as $problem) {
            $key = $problem['field_id'] === null ? 'term_roles' : 'term_roles.'.$problem['field_id'];
            $errors[$key][] = $problem['message'];
        }

        return $errors;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use RuntimeException;

/**
 * Terms that cannot be recorded, with every reason keyed by field so a form can put each one
 * beside its input. Nothing was written.
 */
final class InvalidContractTerms extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', array_merge(...array_values($errors))) ?: 'The terms are not valid.');
    }

    public static function field(string $field, string $message): self
    {
        return new self([$field => [$message]]);
    }
}

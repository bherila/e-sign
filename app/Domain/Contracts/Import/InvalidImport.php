<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use RuntimeException;

/**
 * An import request that cannot be carried out as written, with every reason keyed by the field
 * it is about, so a form puts each one beside its input and a manifest line reports them all.
 * Nothing was written.
 */
final class InvalidImport extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', array_merge(...array_values($errors))) ?: 'The import request is not valid.');
    }

    public static function field(string $field, string $message): self
    {
        return new self([$field => [$message]]);
    }
}

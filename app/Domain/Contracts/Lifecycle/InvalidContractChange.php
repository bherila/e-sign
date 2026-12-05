<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Lifecycle;

use RuntimeException;

/**
 * A request to change a contract — record a notice, move an instrument, send an envelope against
 * one — that cannot be carried out as written. Every reason, keyed by the request's own field
 * names, so a form shows each beside its input. Answered as `422 validation_failed`.
 */
final class InvalidContractChange extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', array_merge(...array_values($errors))) ?: 'The request to change the contract is not valid.');
    }

    public static function field(string $field, string $message): self
    {
        return new self([$field => [$message]]);
    }
}

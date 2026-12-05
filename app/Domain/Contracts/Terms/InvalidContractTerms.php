<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use App\Domain\Contracts\ContractRecorder;
use RuntimeException;

/**
 * Terms that cannot be recorded, with every reason keyed by field so a form can put each one
 * beside its input. Nothing was written.
 *
 * A reason that comes from two terms disagreeing is keyed by one of them, which need not be one
 * the caller sent (an effective date later than an end recorded earlier is reported against the
 * end). {@see $causes} names, for such a key, every term whose value took part, so a caller that
 * must drop what it sent rather than ask a person ({@see ContractRecorder})
 * can find which of its own values to leave out.
 */
final class InvalidContractTerms extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     * @param  array<string, list<string>>  $causes  By error key: the terms whose values conflict, the key's own first.
     */
    public function __construct(public readonly array $errors, public readonly array $causes = [])
    {
        parent::__construct(implode(' ', array_merge(...array_values($errors))) ?: 'The terms are not valid.');
    }

    public static function field(string $field, string $message): self
    {
        return new self([$field => [$message]]);
    }
}

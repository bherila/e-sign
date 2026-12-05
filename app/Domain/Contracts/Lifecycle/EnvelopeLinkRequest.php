<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Lifecycle;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Terms\TermDate;

/**
 * "Send this envelope as an amendment (or renewal, termination, …) of that contract", parsed.
 *
 * The contract is named by `id` or by the workspace's own `reference`, exactly one. `kind` is any
 * kind but `original` ({@see InstrumentKind::SENDABLE_AGAINST}); `restates` only goes with an
 * amendment; `effective_date` is the day the document takes effect, when the sender knows it —
 * for a termination it also becomes the termination's effective date once the envelope completes.
 */
final readonly class EnvelopeLinkRequest
{
    private function __construct(
        public ?string $contractId,
        public ?string $contractReference,
        public InstrumentKind $kind,
        public bool $restates,
        public ?TermDate $effectiveOn,
    ) {}

    /**
     * @param  array<string, mixed>  $input  The `contract` object from a request body.
     *
     * @throws InvalidContractChange keyed `contract.<field>`.
     */
    public static function fromInput(array $input): self
    {
        $errors = [];
        $id = self::text($input['id'] ?? null);
        $reference = self::text($input['reference'] ?? null);

        if (($id === null) === ($reference === null)) {
            $errors['contract.id'][] = 'Name the contract by id or by reference: exactly one of the two.';
        }

        $kind = InstrumentKind::tryFrom((string) self::text($input['kind'] ?? null));

        if ($kind === null || ! in_array($kind, InstrumentKind::SENDABLE_AGAINST, true)) {
            $errors['contract.kind'][] = 'Say what the envelope is to the contract: one of '
                .implode(', ', array_map(static fn (InstrumentKind $sendable): string => $sendable->value, InstrumentKind::SENDABLE_AGAINST))
                .'. An original starts a contract of its own; send it without a contract.';
        }

        $restates = $input['restates'] ?? false;

        if (! is_bool($restates)) {
            $restates = filter_var($restates, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($restates === null) {
                $errors['contract.restates'][] = 'restates must be true or false.';
                $restates = false;
            }
        }

        if ($restates && $kind !== null && $kind !== InstrumentKind::Amendment) {
            $errors['contract.restates'][] = 'Only an amendment can restate the contract.';
        }

        $effective = null;
        $stated = self::text($input['effective_date'] ?? null);

        if ($stated !== null && ($effective = TermDate::tryParse($stated)) === null) {
            $errors['contract.effective_date'][] = 'effective_date must be a date written as YYYY-MM-DD.';
        }

        if ($errors !== [] || $kind === null) {
            throw new InvalidContractChange($errors);
        }

        return new self($id, $reference, $kind, $restates, $effective);
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}

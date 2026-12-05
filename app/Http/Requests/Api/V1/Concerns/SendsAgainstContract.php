<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Concerns;

use App\Domain\Identity\Credentials\Scope;
use App\Domain\Integration\Native\ApiException;
use App\Domain\Integration\Native\ErrorCode;

/**
 * The optional `contract` object on `POST /envelopes` and `PATCH /envelopes/{id}`: send this
 * envelope against an existing contract (docs/contracts/README.md, "Sending against a
 * contract").
 *
 * Only the shape is checked here; what it says is parsed by the Contracts module
 * (`Contracts\Lifecycle\EnvelopeLinkRequest`), so the two surfaces that accept it — this API and
 * the sender's pages — give one answer. Writing to a contract's history is `contracts:write`, on
 * top of the `envelopes:write` the route already needs, so a credential that may send envelopes
 * is not thereby allowed to change contracts.
 */
trait SendsAgainstContract
{
    /**
     * @return array<string, mixed>
     */
    protected function contractRules(): array
    {
        return [
            'contract' => ['sometimes', 'nullable', 'array'],
            'contract.id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'contract.reference' => ['sometimes', 'nullable', 'string', 'max:191'],
            'contract.kind' => ['sometimes', 'nullable', 'string', 'max:32'],
            'contract.restates' => ['sometimes', 'nullable', 'boolean'],
            'contract.effective_date' => ['sometimes', 'nullable', 'string', 'max:10'],
        ];
    }

    /** Whether the body says anything about a contract, `null` (clear it) included. */
    public function contractSpecified(): bool
    {
        return $this->has('contract');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function contractLink(): ?array
    {
        $contract = $this->validated('contract');

        return is_array($contract) ? $contract : null;
    }

    /**
     * @throws ApiException `insufficient_scope` for a credential without `contracts:write`.
     */
    public function assertMaySendAgainstContract(): void
    {
        if ($this->contractSpecified() && ! $this->principal()->hasScope(Scope::ContractsWrite)) {
            throw ApiException::of(
                ErrorCode::InsufficientScope,
                'Sending an envelope against a contract writes to that contract\'s history, which needs the contracts:write scope as well.',
                ['required_scope' => Scope::ContractsWrite->value],
            );
        }
    }
}

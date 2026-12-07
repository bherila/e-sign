<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Concerns;

/**
 * The optional `contract` object on `POST /envelopes` and `PATCH /envelopes/{id}`: send this
 * envelope against an existing contract (docs/contracts/README.md, "Sending against a
 * contract").
 *
 * Only the shape is checked here; what it says is parsed by the Contracts module
 * (`Contracts\Lifecycle\EnvelopeLinkRequest`), so the two surfaces that accept it — this API and
 * the sender's pages — give one answer. Writing to a contract's history is `contracts:write`, on
 * top of the `envelopes:write` the route already needs, so a credential that may send envelopes
 * is not thereby allowed to change contracts. That is enforced on the route
 * (App\Http\Middleware\Api\RequireScopeForField in routes/api.php), not here, so that it runs
 * before an `Idempotency-Key` replay as well as before a fresh call.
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
}

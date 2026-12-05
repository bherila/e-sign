<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Contracts\Lifecycle\InstrumentMover;

/**
 * `POST /api/v1/contracts/{contract}/instruments/{instrument}/move` — move an instrument attached
 * to the wrong contract to the right one, named by `to_contract_id` or `to_contract_reference`,
 * with a reason that stays in both histories.
 */
class MoveContractInstrumentRequest extends ApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'to_contract_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'to_contract_reference' => ['sometimes', 'nullable', 'string', 'max:191'],
            'reason' => ['required', 'string', 'max:'.InstrumentMover::MAX_REASON_LENGTH],
        ];
    }

    public function toContractId(): ?string
    {
        $value = $this->validated('to_contract_id');

        return is_string($value) ? $value : null;
    }

    public function toContractReference(): ?string
    {
        $value = $this->validated('to_contract_reference');

        return is_string($value) ? $value : null;
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    public function contractId(): string
    {
        return $this->routeValue('contract');
    }

    public function instrumentId(): string
    {
        return $this->routeValue('instrument');
    }
}

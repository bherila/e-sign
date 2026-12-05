<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A contract. In a list, `instrument_count` stands in for the history; `GET /contracts/{id}`
 * adds `instruments`, in order.
 *
 * `status` is derived, never set (docs/contracts/README.md). `flags` lists what about the
 * history needs a person's attention, each with the reason it was raised. `legal_hold` says
 * whether a hold covers the contract and every instrument in it; who placed it and why are on
 * the audit trail, not on this surface.
 *
 * @mixin Contract
 */
class ContractResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Contract $contract */
        $contract = $this->resource;

        $payload = [
            'id' => $contract->public_id,
            'title' => $contract->title,
            'reference' => $contract->reference,
            'status' => $contract->status->value,
            'counterparties' => array_map(static fn (array $party): array => [
                'name' => $party['name'] ?? null,
                'email' => $party['email'] ?? null,
            ], array_values($contract->counterparties)),
            'flags' => array_map(static fn (string $flag, array $detail): array => [
                'flag' => $flag,
                'reason' => $detail['reason'] ?? null,
                'raised_at' => $detail['raised_at'] ?? null,
            ], array_keys($contract->raisedFlags()), array_values($contract->raisedFlags())),
            'ended_at' => $contract->ended_at?->toIso8601String(),
            'legal_hold' => $contract->isUnderLegalHold(),
            'created_at' => $contract->created_at?->toIso8601String(),
            'updated_at' => $contract->updated_at?->toIso8601String(),
        ];

        if ($contract->relationLoaded('instruments')) {
            $payload['instruments'] = array_map(
                static fn (ContractInstrument $instrument): array => ContractInstrumentResource::make($instrument)->resolve($request),
                array_values($contract->instruments->all()),
            );
            $payload['instrument_count'] = count($payload['instruments']);
        } else {
            $payload['instrument_count'] = (int) ($contract->getAttribute('instruments_count') ?? 0);
        }

        return $payload;
    }
}

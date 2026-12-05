<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

/**
 * `GET /api/v1/contracts/{contract}/history` — the contract's history, oldest first, paged by
 * `cursor` and `limit` like every list here.
 */
class ContractHistoryRequest extends ApiPaginatedRequest
{
    public function contractId(): string
    {
        return $this->routeValue('contract');
    }
}

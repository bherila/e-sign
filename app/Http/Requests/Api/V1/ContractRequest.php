<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Integration\Native\ContractCatalog;

/**
 * One contract, resolved inside the credential's workspace through
 * {@see ContractCatalog::find()}, so another tenant's id is a 404 rather than a 403.
 */
class ContractRequest extends ApiRequest
{
    private ?Contract $resolvedContract = null;

    public function contract(): Contract
    {
        return $this->resolvedContract ??= app(ContractCatalog::class)
            ->find($this->workspace(), $this->routeValue('contract'));
    }
}

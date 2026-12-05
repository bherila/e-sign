<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Integration\Native\ContractCatalog;
use App\Http\Requests\Api\V1\ContractRequest;
use App\Http\Requests\Api\V1\ListContractsRequest;
use App\Http\Resources\Api\V1\ContractResource;
use Illuminate\Http\JsonResponse;

/**
 * Contracts, read-only: the list and one contract with its instruments.
 *
 * There is no write here, deliberately. A contract is created by an envelope completing, and its
 * status is derived from its instruments; nothing a caller sends can set either
 * (docs/contracts/README.md).
 */
class ContractController extends ApiController
{
    public function __construct(private readonly ContractCatalog $catalog) {}

    public function index(ListContractsRequest $request): JsonResponse
    {
        return $this->page(
            $request,
            $this->catalog->list(
                $request->workspace(),
                $request->statuses(),
                $request->reference(),
                $request->counterparty(),
                $request->cursor(),
                $request->limit(),
            ),
            ContractResource::class,
        );
    }

    public function show(ContractRequest $request): JsonResponse
    {
        return $this->item(ContractResource::make($request->contract())->resolve($request));
    }
}

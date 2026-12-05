<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Integration\Native\ContractCatalog;
use App\Domain\Integration\Native\ContractTermsService;
use App\Http\Requests\Api\V1\ContractRequest;
use App\Http\Requests\Api\V1\ListContractsRequest;
use App\Http\Requests\Api\V1\SetContractTermsRequest;
use App\Http\Resources\Api\V1\ContractResource;
use Illuminate\Http\JsonResponse;

/**
 * Contracts: the list, one contract with its instruments and terms, and recording terms on an
 * instrument.
 *
 * A contract is created by an envelope completing, and its status is derived from its terms and
 * the date; nothing a caller sends can set either (docs/contracts/README.md). The one write is
 * terms, and the status a caller reads back from it is the one those terms produce.
 */
class ContractController extends ApiController
{
    public function __construct(
        private readonly ContractCatalog $catalog,
        private readonly ContractTermsService $terms,
    ) {}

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
                $request->expiringBefore(),
            ),
            ContractResource::class,
        );
    }

    public function show(ContractRequest $request): JsonResponse
    {
        return $this->item(ContractResource::make($request->contract())->resolve($request));
    }

    /**
     * Append terms to one instrument and answer with the contract as it now reads: effective
     * terms, the recomputed status and dates, and the history including this change.
     */
    public function setTerms(SetContractTermsRequest $request): JsonResponse
    {
        $contract = $this->terms->set(
            $request->workspace(),
            $request->contractId(),
            $request->instrumentId(),
            $request->terms(),
            $request->note(),
            $request->credential(),
        );

        return $this->item(ContractResource::make($contract)->resolve($request));
    }
}

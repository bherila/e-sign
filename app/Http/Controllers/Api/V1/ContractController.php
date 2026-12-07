<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Integration\Native\ContractCatalog;
use App\Domain\Integration\Native\ContractChangeService;
use App\Domain\Integration\Native\ContractTermsService;
use App\Http\Requests\Api\V1\ContractHistoryRequest;
use App\Http\Requests\Api\V1\ContractRequest;
use App\Http\Requests\Api\V1\ListContractsRequest;
use App\Http\Requests\Api\V1\MoveContractInstrumentRequest;
use App\Http\Requests\Api\V1\RecordContractNoticeRequest;
use App\Http\Requests\Api\V1\SetContractTermsRequest;
use App\Http\Resources\Api\V1\ContractHistoryEntryResource;
use App\Http\Resources\Api\V1\ContractInstrumentResource;
use App\Http\Resources\Api\V1\ContractResource;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Contracts: the list, one contract with its instruments and terms, its history, recording terms
 * on an instrument, recording a notice, and moving an instrument.
 *
 * A contract is created by an envelope completing or an import, and its status is derived from
 * its terms and the date; nothing a caller sends can set it (docs/contracts/README.md). The writes
 * here change what the status is derived from, and answer with the status that produced.
 */
class ContractController extends ApiController
{
    public function __construct(
        private readonly ContractCatalog $catalog,
        private readonly ContractTermsService $terms,
        private readonly ContractChangeService $changes,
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
            $request->person(),
        );

        return $this->item(ContractResource::make($contract)->resolve($request));
    }

    /**
     * Record a notice nobody signed. Answers with the contract as it now reads — a termination's
     * date already folded into the terms and the status — and the instrument recorded.
     */
    public function recordNotice(RecordContractNoticeRequest $request): JsonResponse
    {
        $recorded = $this->changes->recordNotice(
            $request->workspace(),
            $request->contractId(),
            $request->noticeInput(),
            credential: $request->credential(),
            person: $request->person(),
        );

        return $this->item([
            'contract' => ContractResource::make($recorded['contract'])->resolve($request),
            'instrument' => ContractInstrumentResource::make($recorded['instrument'])->resolve($request),
        ], Response::HTTP_CREATED);
    }

    /**
     * Move an instrument to another contract in the workspace. Answers with both contracts as they
     * now read, and the move.
     */
    public function move(MoveContractInstrumentRequest $request): JsonResponse
    {
        $moved = $this->changes->move(
            $request->workspace(),
            $request->contractId(),
            $request->instrumentId(),
            $request->toContractId(),
            $request->toContractReference(),
            $request->reason(),
            credential: $request->credential(),
            person: $request->person(),
        );

        return $this->item([
            'move' => [
                'id' => $moved['move']->public_id,
                'instrument_id' => $request->instrumentId(),
                'from_contract_id' => $moved['from']->public_id,
                'from_sequence' => $moved['move']->from_sequence,
                'to_contract_id' => $moved['to']->public_id,
                'to_sequence' => $moved['move']->to_sequence,
                'reason' => $moved['move']->reason,
                'moved_at' => $moved['move']->moved_at->toIso8601String(),
            ],
            'from' => ContractResource::make($moved['from'])->resolve($request),
            'to' => ContractResource::make($moved['to'])->resolve($request),
        ]);
    }

    /** The contract's history, oldest first. */
    public function history(ContractHistoryRequest $request): JsonResponse
    {
        $history = $this->changes->history($request->workspace(), $request->contractId(), $request->cursor(), $request->limit());

        return $this->page($request, $history['page'], ContractHistoryEntryResource::class);
    }
}

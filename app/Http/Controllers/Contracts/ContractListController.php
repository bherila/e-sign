<?php

declare(strict_types=1);

namespace App\Http\Controllers\Contracts;

use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Terms\ContractClock;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Integration\Native\ContractCatalog;
use App\Http\Controllers\Agreements\RespondsWithDomainErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Contracts\ListContractsRequest;
use App\Http\Resources\Api\V1\ContractResource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;

/**
 * A workspace's contracts, for the people in it.
 *
 * The rows are the native API's own contract resources from the same catalog, so the page and an
 * integration polling `GET /api/v1/contracts` see the same thing.
 */
class ContractListController extends Controller
{
    use RespondsWithDomainErrors;

    public function __construct(
        private readonly ContractCatalog $catalog,
        private readonly ContractClock $clock,
    ) {}

    public function index(ListContractsRequest $request): View|JsonResponse
    {
        if (! $request->expectsJson()) {
            $workspace = $request->workspace();

            return view('contracts.index', [
                'title' => 'Contracts',
                'workspace' => $workspace,
                'page' => [
                    'workspace' => ['publicId' => $workspace->public_id, 'name' => $workspace->name],
                    'listUrl' => route('contracts.index', ['workspace' => $workspace->public_id]),
                    'importUrl' => $request->can(WorkspacePermission::ManageContracts)
                        ? route('contracts.import', ['workspace' => $workspace->public_id])
                        : null,
                    'detailUrlTemplate' => route('contracts.show', ['workspace' => $workspace->public_id, 'contract' => '__ID__']),
                    'statuses' => array_map(
                        static fn (ContractStatus $status): array => ['value' => $status->value, 'label' => $status->label()],
                        array_values(array_filter(
                            ContractStatus::cases(),
                            // Reserved and never derived; a chip that can only ever be empty is noise.
                            static fn (ContractStatus $status): bool => $status !== ContractStatus::Superseded,
                        )),
                    ),
                    // "Expiring soon": anything heading for an end, or a notice deadline, within
                    // the lead time — the same window that makes a contract read `expiring`.
                    'expiringSoonBefore' => $this->clock->today()->addDays($this->clock->leadDays())->value,
                    'leadDays' => $this->clock->leadDays(),
                ],
            ]);
        }

        return $this->answering(function () use ($request): JsonResponse {
            $page = $this->catalog->list(
                $request->workspace(),
                ContractCatalog::parseStatuses($request->statusFilter()),
                $request->reference(),
                $request->counterparty(),
                $request->cursor(),
                $request->limit(),
                ContractCatalog::parseDate($request->expiringBefore()),
            );

            return response()->json($page->toResponse(
                static fn (mixed $contract): array => ContractResource::make($contract)->resolve($request),
            ));
        });
    }
}

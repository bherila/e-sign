<?php

declare(strict_types=1);

namespace App\Http\Controllers\Contracts;

use App\Domain\Contracts\Enums\TermField;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Terms\ContractClock;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Integration\Native\ContractTermsService;
use App\Http\Controllers\Agreements\RespondsWithDomainErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Contracts\ContractRequest;
use App\Http\Requests\Contracts\SetContractTermsRequest;
use App\Http\Resources\Api\V1\ContractResource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One contract: who it is with, where it stands, its effective terms and their history, and its
 * instruments, each linked to where it came from.
 *
 * The contract is the native API's own resource. What the page adds is navigation — an
 * instrument signed here links to its agreement, unless retention has since removed that
 * agreement, in which case it is listed without a link rather than with one that 404s — and,
 * for the roles that may record terms (owner, admin, sender), the form to set them. Saving goes
 * through the same service as `POST /api/v1/contracts/{contract}/instruments/{instrument}/terms`.
 */
class ContractController extends Controller
{
    use RespondsWithDomainErrors;

    public function __construct(private readonly ContractTermsService $terms) {}

    public function show(ContractRequest $request): View|JsonResponse
    {
        $contract = $request->contract();
        $payload = $this->payload($request, $request->workspace(), $contract, $request->can(WorkspacePermission::ManageContracts));

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return view('contracts.show', [
            'title' => $contract->title,
            'payload' => $payload,
        ]);
    }

    /**
     * Record terms on one instrument. Answers with the same payload the page was built from, so
     * the page replaces what it shows with what the change produced.
     */
    public function setTerms(SetContractTermsRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $workspace = $request->workspace();
            $contract = $this->terms->set(
                $workspace,
                $request->contractId(),
                $request->instrumentId(),
                $request->terms(),
                $request->note(),
                person: $request->currentUser(),
            );

            return response()->json($this->payload($request, $workspace, $contract, true));
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request, Workspace $workspace, Contract $contract, bool $canEditTerms): array
    {
        $links = [];

        foreach ($contract->instruments as $instrument) {
            /** @var ContractInstrument $instrument */
            $envelope = $instrument->envelope;

            $links[$instrument->public_id] = $envelope !== null && $envelope->deleted_at === null
                ? [
                    'url' => route('agreements.show', ['workspace' => $workspace->public_id, 'envelope' => $envelope->public_id]),
                    'title' => $envelope->title,
                ]
                : null;
        }

        $clock = app(ContractClock::class);

        return [
            'workspace' => ['publicId' => $workspace->public_id, 'name' => $workspace->name],
            'contract' => ContractResource::make($contract)->resolve($request),
            'sources' => $links,
            'listUrl' => route('contracts.index', ['workspace' => $workspace->public_id]),
            'termsUrlTemplate' => $canEditTerms
                ? route('contracts.terms.store', [
                    'workspace' => $workspace->public_id,
                    'contract' => $contract->public_id,
                    'instrument' => '__INSTRUMENT__',
                ])
                : null,
            'termFields' => array_map(
                static fn (TermField $field): array => ['value' => $field->value, 'label' => $field->label()],
                TermField::cases(),
            ),
            'today' => $clock->today()->value,
            'timezone' => $clock->timezone(),
            'leadDays' => $clock->leadDays(),
        ];
    }
}

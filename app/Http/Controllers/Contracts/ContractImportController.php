<?php

declare(strict_types=1);

namespace App\Http\Controllers\Contracts;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Import\ImportedDocuments;
use App\Domain\Contracts\Import\ImportRequestParser;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ImportedRecord;
use App\Domain\Integration\Native\ApiException;
use App\Domain\Integration\Native\ContractImportService;
use App\Http\Controllers\Agreements\RespondsWithDomainErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Contracts\ContractInstrumentDocumentRequest;
use App\Http\Requests\Contracts\ImportContractDocumentRequest;
use App\Http\Requests\Contracts\ImportContractPageRequest;
use App\Http\Resources\Api\V1\ImportedDocumentDownload;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Importing an agreement executed somewhere else, from the contracts pages: the form, the upload,
 * and reading an imported document back.
 *
 * Through the same service as `POST /api/v1/contracts/import`, so the rules and the refusals are
 * the native API's; what the page adds is a file upload instead of base64, and source fields that
 * may be left out (ContractImportService::importFile()).
 */
class ContractImportController extends Controller
{
    use RespondsWithDomainErrors;

    /** How many contracts the form offers to link a non-original to; the rest by reference. */
    private const CONTRACT_CHOICES = 500;

    public function __construct(private readonly ContractImportService $imports) {}

    public function create(ImportContractPageRequest $request): View
    {
        $workspace = $request->workspace();

        $recent = Contract::query()
            ->where('workspace_id', $workspace->getKey())
            ->orderByDesc('id')
            ->limit(self::CONTRACT_CHOICES)
            ->get(['id', 'public_id', 'title', 'reference']);

        // The contract the page was opened from is always offered, however old: the link on its
        // own page must preselect it. Looked up inside the workspace, so another's is ignored.
        $requested = $request->preselectedContract();

        if ($requested !== null && ! $recent->contains('public_id', $requested)) {
            $preselected = Contract::query()
                ->where('workspace_id', $workspace->getKey())
                ->where('public_id', $requested)
                ->first(['id', 'public_id', 'title', 'reference']);

            if ($preselected !== null) {
                $recent->prepend($preselected);
            }
        }

        $contracts = $recent
            ->map(static fn (Contract $contract): array => [
                'id' => $contract->public_id,
                'title' => $contract->title,
                'reference' => $contract->reference,
            ])
            ->all();

        return view('contracts.import', [
            'title' => 'Import a signed document',
            'page' => [
                'workspace' => ['publicId' => $workspace->public_id, 'name' => $workspace->name],
                'importUrl' => route('contracts.import.store', ['workspace' => $workspace->public_id]),
                'listUrl' => route('contracts.index', ['workspace' => $workspace->public_id]),
                'contracts' => $contracts,
                // Only a contract that is on offer; another workspace's id is dropped.
                'preselectedContract' => in_array($requested, array_column($contracts, 'id'), true) ? $requested : null,
                'kinds' => array_map(
                    static fn (InstrumentKind $kind): array => ['value' => $kind->value, 'label' => $kind->label()],
                    InstrumentKind::cases(),
                ),
                'hashAlgorithms' => ImportRequestParser::HASH_ALGORITHMS,
                'maxBytes' => ImportedDocuments::MAX_BYTES,
                'label' => ImportedRecord::LABEL,
            ],
        ]);
    }

    /** One PDF from the form. Answers with where it went, so the page can go there. */
    public function store(ImportContractDocumentRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $workspace = $request->workspace();
            $outcome = $this->imports->importFile(
                $workspace,
                $request->importInput(),
                $request->fileBytes(),
                $request->fileName(),
                $request->currentUser(),
            );

            return response()->json([
                'outcome' => $outcome->outcome,
                'contractId' => $outcome->contract->public_id,
                'instrumentId' => $outcome->instrument->public_id,
                'verification' => $outcome->record->verification->value,
                'contractUrl' => route('contracts.show', [
                    'workspace' => $workspace->public_id,
                    'contract' => $outcome->contract->public_id,
                ]),
            ], $outcome->changedAnything() ? 201 : 200);
        });
    }

    /** An imported instrument's PDF, as received. */
    public function document(ContractInstrumentDocumentRequest $request): StreamedResponse
    {
        try {
            $found = $this->imports->document($request->workspace(), $request->contractId(), $request->instrumentId());
        } catch (ApiException) {
            abort(404);
        }

        return ImportedDocumentDownload::response($found);
    }
}

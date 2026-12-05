<?php

declare(strict_types=1);

namespace App\Http\Controllers\Contracts;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\InstrumentSource;
use App\Domain\Contracts\Enums\TermField;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Terms\ContractClock;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Integration\Native\ContractChangeService;
use App\Domain\Integration\Native\ContractTermsService;
use App\Http\Controllers\Agreements\RespondsWithDomainErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Contracts\ContractHistoryPageRequest;
use App\Http\Requests\Contracts\ContractRequest;
use App\Http\Requests\Contracts\MoveContractInstrumentRequest;
use App\Http\Requests\Contracts\RecordContractNoticeRequest;
use App\Http\Requests\Contracts\SetContractTermsRequest;
use App\Http\Resources\Api\V1\ContractHistoryEntryResource;
use App\Http\Resources\Api\V1\ContractResource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One contract: who it is with, where it stands, its effective terms and their history, and its
 * instruments, each linked to where it came from.
 *
 * The contract is the native API's own resource. What the page adds is navigation — an
 * instrument signed here links to its agreement, and an imported one to its PDF, unless retention
 * has since removed either, in which case it is listed without a link rather than with one that
 * 404s — a link to import another document into it, and,
 * for the roles that may record terms (owner, admin, sender), the forms to set them, record a
 * notice, move a document and send an agreement against the contract. Each goes through the same
 * service as the native API's endpoint. The history is read a page at a time from this page, in
 * the API's own shape, by every role.
 */
class ContractController extends Controller
{
    use RespondsWithDomainErrors;

    public function __construct(
        private readonly ContractTermsService $terms,
        private readonly ContractChangeService $changes,
    ) {}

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
     * Record a notice nobody signed, with the letter if there is one. Answers with the page's
     * payload as the change left it.
     */
    public function recordNotice(RecordContractNoticeRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $workspace = $request->workspace();
            $recorded = $this->changes->recordNotice(
                $workspace,
                $request->contractId(),
                $request->noticeInput(),
                $request->fileBytes(),
                $request->fileName(),
                person: $request->currentUser(),
            );

            return response()->json($this->payload($request, $workspace, $recorded['contract'], true), 201);
        });
    }

    /**
     * Move one instrument to another contract. Answers with this contract's payload as the move
     * left it, and where the instrument went.
     */
    public function move(MoveContractInstrumentRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $workspace = $request->workspace();
            $moved = $this->changes->move(
                $workspace,
                $request->contractId(),
                $request->instrumentId(),
                $request->toContractId(),
                $request->toContractReference(),
                $request->reason(),
                person: $request->currentUser(),
            );

            return response()->json($this->payload($request, $workspace, $moved['from'], true) + [
                'movedTo' => [
                    'id' => $moved['to']->public_id,
                    'title' => $moved['to']->title,
                    'url' => route('contracts.show', ['workspace' => $workspace->public_id, 'contract' => $moved['to']->public_id]),
                ],
            ]);
        });
    }

    /** One page of the contract's history, oldest first, in the native API's own shape. */
    public function history(ContractHistoryPageRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $history = $this->changes->history($request->workspace(), $request->contractId(), $request->cursor(), $request->limit());

            return response()->json($history['page']->toResponse(
                static fn (mixed $event): array => ContractHistoryEntryResource::make($event)->resolve($request),
            ));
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
            $record = $instrument->importedRecord;

            if ($record !== null) {
                // An imported document — or a recorded notice's letter — links to its own bytes,
                // while retention has kept them.
                $links[$instrument->public_id] = $record->bytesPurged()
                    ? null
                    : [
                        'url' => route('contracts.instruments.document', [
                            'workspace' => $workspace->public_id,
                            'contract' => $contract->public_id,
                            'instrument' => $instrument->public_id,
                        ]),
                        'title' => $record->file_name ?? ($instrument->source === InstrumentSource::Recorded ? 'Notice' : 'Imported document'),
                        'download' => true,
                    ];

                continue;
            }

            if ($instrument->source === InstrumentSource::Recorded) {
                $links[$instrument->public_id] = null;

                continue;
            }

            $envelope = $instrument->envelope;

            $links[$instrument->public_id] = $envelope !== null && $envelope->deleted_at === null
                ? [
                    'url' => route('agreements.show', ['workspace' => $workspace->public_id, 'envelope' => $envelope->public_id]),
                    'title' => $envelope->title,
                    'download' => false,
                ]
                : null;
        }

        $clock = app(ContractClock::class);
        $ids = ['workspace' => $workspace->public_id, 'contract' => $contract->public_id];

        return [
            'workspace' => ['publicId' => $workspace->public_id, 'name' => $workspace->name],
            'contract' => ContractResource::make($contract)->resolve($request),
            'sources' => $links,
            'listUrl' => route('contracts.index', ['workspace' => $workspace->public_id]),
            // The same permission as terms: owner, admin and sender import, the auditor reads.
            'importUrl' => $canEditTerms
                ? route('contracts.import', ['workspace' => $workspace->public_id, 'contract' => $contract->public_id])
                : null,
            'termsUrlTemplate' => $canEditTerms
                ? route('contracts.terms.store', [
                    'workspace' => $workspace->public_id,
                    'contract' => $contract->public_id,
                    'instrument' => '__INSTRUMENT__',
                ])
                : null,
            // Recording a notice, moving a document and sending an agreement against this contract
            // are the same permission as terms.
            'noticeUrl' => $canEditTerms ? route('contracts.notices.store', $ids) : null,
            'moveUrlTemplate' => $canEditTerms
                ? route('contracts.instruments.move', $ids + ['instrument' => '__INSTRUMENT__'])
                : null,
            'sendUrl' => $canEditTerms ? route('agreements.create', ['workspace' => $workspace->public_id, 'contract' => $contract->public_id]) : null,
            'historyUrl' => route('contracts.history', $ids),
            'recordableKinds' => array_map(
                static fn (InstrumentKind $kind): array => ['value' => $kind->value, 'label' => $kind->label()],
                InstrumentKind::RECORDABLE,
            ),
            'sendableKinds' => array_map(
                static fn (InstrumentKind $kind): array => ['value' => $kind->value, 'label' => $kind->label()],
                InstrumentKind::SENDABLE_AGAINST,
            ),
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

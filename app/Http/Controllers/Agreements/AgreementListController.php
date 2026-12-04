<?php

declare(strict_types=1);

namespace App\Http\Controllers\Agreements;

use App\Domain\Delivery\Mail\RecipientDeliveryReader;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Integration\Native\EnvelopeCatalog;
use App\Http\Controllers\Controller;
use App\Http\Requests\Agreements\ListAgreementsRequest;
use App\Http\Resources\Api\V1\EnvelopeSummaryResource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

/**
 * A workspace's agreements, for the people in it.
 *
 * The rows are the native API's own envelope summaries from the same catalog, so the page and
 * an integration polling `GET /api/v1/envelopes` see the same thing.
 */
class AgreementListController extends Controller
{
    use RespondsWithDomainErrors;

    public function __construct(
        private readonly EnvelopeCatalog $catalog,
        private readonly RecipientDeliveryReader $deliveries,
    ) {}

    public function index(ListAgreementsRequest $request): View|JsonResponse
    {
        if (! $request->expectsJson()) {
            $workspace = $request->workspace();
            $canCreate = $request->can(WorkspacePermission::CreateEnvelopes);

            return view('agreements.index', [
                'title' => 'Agreements',
                'workspace' => $workspace,
                'page' => [
                    'workspace' => ['publicId' => $workspace->public_id, 'name' => $workspace->name],
                    'listUrl' => route('agreements.index', ['workspace' => $workspace->public_id]),
                    'detailUrlTemplate' => Route::has('agreements.show')
                        ? route('agreements.show', ['workspace' => $workspace->public_id, 'envelope' => '__ID__'])
                        : null,
                    'newUrl' => $canCreate && Route::has('agreements.create')
                        ? route('agreements.create', ['workspace' => $workspace->public_id])
                        : null,
                    // The in-app alert: invitations that did not reach the person being waited
                    // on. Shown to whoever may act on it (resend, correct the address, cancel),
                    // and to nobody else. No email is sent about a bounce.
                    'attention' => $canCreate ? $this->attention($workspace) : [],
                ],
            ]);
        }

        return $this->answering(function () use ($request): JsonResponse {
            $page = $this->catalog->list(
                $request->workspace(),
                EnvelopeCatalog::parseStates($request->stateFilter()),
                $request->search(),
                $request->cursor(),
                $request->limit(),
            );

            return response()->json($page->toResponse(
                static fn (mixed $envelope): array => EnvelopeSummaryResource::make($envelope)->resolve($request),
            ));
        });
    }

    /**
     * @return list<array{envelopeId: string, title: string, recipientName: string|null, recipientEmail: string|null, state: string, bounceType: string|null, at: string|null, url: string}>
     */
    private function attention(Workspace $workspace): array
    {
        if (! Route::has('agreements.show')) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'envelopeId' => $row['envelope']->public_id,
            'title' => $row['envelope']->title,
            'recipientName' => $row['recipient']?->name,
            'recipientEmail' => $row['recipient']?->email,
            'state' => $row['delivery']->state->value,
            'bounceType' => $row['delivery']->bounce?->type,
            'at' => $row['delivery']->at?->toIso8601String(),
            'url' => route('agreements.show', ['workspace' => $workspace->public_id, 'envelope' => $row['envelope']->public_id]),
        ], $this->deliveries->needingAttention($workspace));
    }
}

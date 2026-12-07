<?php

declare(strict_types=1);

namespace App\Http\Controllers\Agreements;

use App\Domain\Delivery\Mail\RecipientDeliveryReader;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Integration\Native\EnvelopeCatalog;
use App\Domain\Integration\SendRequests\SendRequest;
use App\Domain\Integration\SendRequests\SendRequests;
use App\Http\Controllers\Controller;
use App\Http\Requests\Agreements\ListAgreementsRequest;
use App\Http\Resources\Api\V1\EnvelopeSummaryResource;
use App\Models\User;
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
        private readonly SendRequests $sendRequests,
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
                    // Agents waiting for a person to approve a send (issue #252): the ones this
                    // person may decide, which is their own agents' and, for an owner or
                    // administrator, everyone's. Each row of the list carries a badge for them.
                    'approvals' => $this->approvals($workspace, $request->currentUser()),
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
     * @return list<array{requestId: string, envelopeId: string, title: string, requestedBy: string, requestedAt: string, expiresAt: string, url: string}>
     */
    private function approvals(Workspace $workspace, User $viewer): array
    {
        if (! Route::has('agreements.show')) {
            return [];
        }

        return array_map(static fn (SendRequest $request): array => [
            'requestId' => $request->public_id,
            'envelopeId' => $request->envelope->public_id,
            'title' => $request->envelope->title,
            'requestedBy' => $request->requesterLabel(),
            'requestedAt' => $request->requested_at->toIso8601String(),
            'expiresAt' => $request->expires_at->toIso8601String(),
            'url' => route('agreements.show', ['workspace' => $workspace->public_id, 'envelope' => $request->envelope->public_id]),
        ], $this->sendRequests->pendingVisibleTo($workspace, $viewer));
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

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Contracts;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Http\Controllers\Controller;
use App\Http\Requests\Contracts\ContractRequest;
use App\Http\Resources\Api\V1\ContractResource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;

/**
 * One contract: who it is with, where it stands, and its history of instruments, each linked to
 * where it came from.
 *
 * The contract is the native API's own resource. What the page adds is navigation: an
 * instrument signed here links to its agreement, unless retention has since removed that
 * agreement, in which case it is listed without a link rather than with one that 404s.
 */
class ContractController extends Controller
{
    public function show(ContractRequest $request): View|JsonResponse
    {
        $contract = $request->contract();
        $payload = $this->payload($request, $contract);

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return view('contracts.show', [
            'title' => $contract->title,
            'payload' => $payload,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ContractRequest $request, Contract $contract): array
    {
        $workspace = $request->workspace();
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

        return [
            'workspace' => ['publicId' => $workspace->public_id, 'name' => $workspace->name],
            'contract' => ContractResource::make($contract)->resolve($request),
            'sources' => $links,
            'listUrl' => route('contracts.index', ['workspace' => $workspace->public_id]),
        ];
    }
}

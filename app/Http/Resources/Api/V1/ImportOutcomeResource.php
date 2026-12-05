<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Contracts\Import\ImportOutcome;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Integration\Native\ContractCatalog;
use Illuminate\Http\Request;

/**
 * The answer to an import: `outcome` (`created`, `attached` or `already_imported`), the
 * `instrument` the document is, and the `contract` as it now reads — status, flags and history
 * included — re-read through the catalog so it is exactly what `GET /contracts/{id}` returns.
 */
final class ImportOutcomeResource
{
    /**
     * @return array{outcome: string, instrument: array<string, mixed>, contract: array<string, mixed>}
     */
    public static function payload(ContractCatalog $catalog, Workspace $workspace, ImportOutcome $outcome, Request $request): array
    {
        $contract = $catalog->find($workspace, $outcome->contract->public_id);
        $instrument = $contract->instruments->first(
            static fn (ContractInstrument $candidate): bool => $candidate->public_id === $outcome->instrument->public_id,
        ) ?? $outcome->instrument;

        return [
            'outcome' => $outcome->outcome,
            'instrument' => ContractInstrumentResource::make($instrument)->resolve($request),
            'contract' => ContractResource::make($contract)->resolve($request),
        ];
    }

    /** 201 when the import wrote something, 200 when it was already done. */
    public static function status(ImportOutcome $outcome): int
    {
        return $outcome->changedAnything() ? 201 : 200;
    }
}

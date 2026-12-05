<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Contracts\Models\ContractInstrument;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One executed document in a contract's history, and where it came from.
 *
 * `source` is `envelope` (signed here; `envelope_id` names it and `GET /envelopes/{id}` reads
 * it), `imported` (`imported_record` describes it) or `recorded` (a notice nobody signed; `note`
 * is the reason given, and `imported_record` the letter when one was kept). `source_label` says
 * which in words: "Signed here", "Imported — not executed here" or "Recorded — not signed".
 * `attached_by` carries the actor's kind and label, never an internal user id.
 *
 * @mixin ContractInstrument
 */
class ContractInstrumentResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ContractInstrument $instrument */
        $instrument = $this->resource;

        return [
            'id' => $instrument->public_id,
            'sequence' => $instrument->sequence,
            'kind' => $instrument->kind->value,
            'restates' => $instrument->restates,
            'source' => $instrument->source->value,
            'source_label' => $instrument->sourceLabel(),
            'envelope_id' => $instrument->envelope?->public_id,
            'imported_record' => $instrument->importedRecord === null
                ? null
                : ImportedRecordResource::make($instrument->importedRecord)->resolve($request),
            'executed_at' => $instrument->executed_at?->toIso8601String(),
            'effective_at' => $instrument->effective_at?->toIso8601String(),
            'attached_at' => $instrument->attached_at->toIso8601String(),
            'attached_by' => [
                'type' => $instrument->attached_by_type,
                'label' => $instrument->attached_by_label,
            ],
            'note' => $instrument->note,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Contracts\Models\ImportedRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An imported document: what was received and where the caller says it came from.
 *
 * `sha256` is this service's own digest over the bytes as received; `source.hash` is the one the
 * source system gave, and `verification` what comparing the two found (`matched`, `mismatched`,
 * or `unverifiable` when the source gave none). `embedded_signatures` is always `not_validated`:
 * the document was executed elsewhere and nothing here checks its signatures. `label` is always
 * "Imported — not executed here". `bytes_purged_at` is set once retention has removed the bytes;
 * the rest of the record stays.
 *
 * @mixin ImportedRecord
 */
class ImportedRecordResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ImportedRecord $record */
        $record = $this->resource;

        return [
            'id' => $record->public_id,
            'label' => ImportedRecord::LABEL,
            'file_name' => $record->file_name,
            'sha256' => $record->sha256,
            'bytes' => $record->bytes,
            'source' => [
                'system' => $record->source_system,
                'id' => $record->source_id,
                'hash' => $record->source_hash,
                'hash_algorithm' => $record->source_hash_algorithm,
            ],
            'verification' => $record->verification->value,
            'embedded_signatures' => ImportedRecord::EMBEDDED_SIGNATURES,
            'note' => $record->note,
            'imported_at' => $record->imported_at->toIso8601String(),
            'imported_by' => ['type' => $record->imported_by_type, 'label' => $record->imported_by_label],
            'bytes_purged_at' => $record->bytes_purged_at?->toIso8601String(),
        ];
    }
}

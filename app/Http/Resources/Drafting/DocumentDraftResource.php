<?php

declare(strict_types=1);

namespace App\Http\Resources\Drafting;

use App\Domain\Preparation\Drafting\Models\DocumentDraft;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A saved draft. `variables` is what the source names, in order of first use: the inputs a
 * sender fills in before rendering it.
 *
 * @mixin DocumentDraft
 */
class DocumentDraftResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var DocumentDraft $draft */
        $draft = $this->resource;

        return [
            'id' => $draft->public_id,
            'name' => $draft->name,
            'format' => $draft->format->value,
            'source' => $draft->source,
            'variables' => $draft->variables(),
            'created_by' => $draft->creator === null ? null : ['name' => $draft->creator->name],
            'updated_by' => $draft->editor === null ? null : ['name' => $draft->editor->name],
            'created_at' => $draft->created_at?->toIso8601String(),
            'updated_at' => $draft->updated_at?->toIso8601String(),
        ];
    }
}

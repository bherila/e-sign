<?php

declare(strict_types=1);

namespace App\Http\Requests\Drafting;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Preparation\Drafting\DraftFormat;
use App\Domain\Preparation\Drafting\Models\DocumentDraft;
use Illuminate\Validation\Rule;

/**
 * Previewing a draft, or rendering it into a document: whoever may create envelopes, since the
 * document is the first step of one, exactly as for an upload.
 *
 * Either a saved draft (`draft_id`) or a source (`format` and `source`), never both. A rendered
 * document's audit names the saved draft only when it really is that draft's source, so a
 * draft edited and not saved is sent as a source.
 */
class RenderDraftRequest extends WorkspaceDraftRequest
{
    private ?DocumentDraft $saved = null;

    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::CreateEnvelopes;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'draft_id' => ['nullable', 'string', 'max:26', 'prohibits:format,source'],
            'format' => ['required_without:draft_id', 'string', Rule::enum(DraftFormat::class)],
            'source' => ['required_without:draft_id', 'string', SaveDraftRequest::sourceSize()],
            'values' => ['present', 'array'],
            'values.*' => ['nullable', 'string'],
            'title' => ['sometimes', 'nullable', 'string', 'max:200'],
        ];
    }

    public function savedDraft(): ?DocumentDraft
    {
        $id = $this->input('draft_id');

        if (! is_string($id) || $id === '') {
            return null;
        }

        return $this->saved ??= DocumentDraft::query()
            ->inWorkspace($this->workspace())
            ->where('public_id', $id)
            ->firstOrFail();
    }

    public function draftFormat(): DraftFormat
    {
        return $this->savedDraft()?->format ?? DraftFormat::from((string) $this->input('format'));
    }

    public function draftSource(): string
    {
        return $this->savedDraft()?->source ?? (string) $this->input('source');
    }

    /**
     * Values as text. An empty input arrives as null (ConvertEmptyStringsToNull) and goes on
     * as an empty string, which DraftVariables refuses by name.
     *
     * @return array<string, string>
     */
    public function draftValues(): array
    {
        /** @var array<array-key, string|null> $values */
        $values = (array) $this->input('values', []);
        $out = [];

        foreach ($values as $name => $value) {
            $out[(string) $name] = $value ?? '';
        }

        return $out;
    }

    public function documentTitle(): string
    {
        $title = $this->input('title');

        if (is_string($title) && trim($title) !== '') {
            return trim($title);
        }

        return $this->savedDraft()?->name ?? 'Draft';
    }
}

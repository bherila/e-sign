<?php

declare(strict_types=1);

namespace App\Http\Requests\Drafting;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Preparation\Drafting\DraftFormat;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Creating, changing and deleting a saved draft: whoever may create templates, since a draft
 * is the same kind of reusable starting point. On PATCH every field is optional.
 */
class SaveDraftRequest extends WorkspaceDraftRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::CreateTemplates;
    }

    /** @return array<string, mixed> */
    /** The global TrimStrings skips the drafting routes, to keep a source's edges; a name is trimmed here. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim((string) $this->input('name'))]);
        }
    }

    public function rules(): array
    {
        if ($this->isMethod('DELETE')) {
            return [];
        }

        $required = $this->isMethod('PATCH') ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:200'],
            'format' => [$required, 'string', Rule::enum(DraftFormat::class)],
            'source' => [$required, 'string', self::sourceSize()],
        ];
    }

    /** The source limit is in bytes, which Laravel's `max` on a string does not count. */
    public static function sourceSize(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $max = (int) config('esign.drafting.max_source_bytes', 262_144);

            if (is_string($value) && strlen($value) > $max) {
                $fail('The draft is longer than the '.$max.'-byte limit.');
            }
        };
    }
}

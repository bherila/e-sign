<?php

declare(strict_types=1);

namespace App\Http\Requests\Drafting;

use App\Domain\Identity\Enums\WorkspacePermission;

/** Listing and reading drafts: every workspace role, as for templates. */
class ReadDraftRequest extends WorkspaceDraftRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::View;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}

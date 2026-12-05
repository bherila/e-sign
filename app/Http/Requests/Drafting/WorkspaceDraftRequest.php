<?php

declare(strict_types=1);

namespace App\Http\Requests\Drafting;

use App\Domain\Preparation\Drafting\Models\DocumentDraft;
use App\Http\Requests\Documents\WorkspaceDocumentRequest;

/**
 * Shared resolution and authorization for the drafting routes.
 *
 * The workspace is resolved inside the caller's memberships and the permission checked by
 * WorkspaceDocumentRequest, as for documents. A draft is looked up inside that workspace, so
 * another tenant's draft id is a 404, never a 403.
 */
abstract class WorkspaceDraftRequest extends WorkspaceDocumentRequest
{
    private ?DocumentDraft $draft = null;

    public function draft(): DocumentDraft
    {
        $id = $this->route('draft');

        return $this->draft ??= DocumentDraft::query()
            ->inWorkspace($this->workspace())
            ->where('public_id', is_string($id) ? $id : '')
            ->firstOrFail();
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Contracts;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * GET /workspaces/{workspace}/contracts/import — the form for importing one document.
 *
 * Owner, admin and sender, like recording terms; the auditor reads contracts and gets a 403 here.
 * `?contract=` preselects the contract a non-original belongs to, as the contract page's own
 * "Import a document" link does.
 */
class ImportContractPageRequest extends WorkspaceScopedRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageContracts;
    }

    public function preselectedContract(): ?string
    {
        $value = $this->query('contract');

        return is_string($value) && preg_match('/^[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}$/D', $value) === 1 ? $value : null;
    }
}

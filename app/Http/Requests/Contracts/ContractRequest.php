<?php

declare(strict_types=1);

namespace App\Http\Requests\Contracts;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * One contract in a workspace. Looked up inside the already-resolved workspace, so another
 * workspace's id is a 404 exactly like one that does not exist.
 */
class ContractRequest extends WorkspaceScopedRequest
{
    private ?Contract $resolvedContract = null;

    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::View;
    }

    public function contract(): Contract
    {
        return $this->resolvedContract ??= Contract::query()
            ->where('workspace_id', $this->workspace()->getKey())
            ->where('public_id', $this->routeString('contract'))
            ->with(['instruments.envelope', 'instruments.importedRecord', 'terms.instrument'])
            ->firstOrFail();
    }
}

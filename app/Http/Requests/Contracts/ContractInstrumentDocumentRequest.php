<?php

declare(strict_types=1);

namespace App\Http\Requests\Contracts;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * GET /workspaces/{workspace}/contracts/{contract}/instruments/{instrument}/document — an imported
 * instrument's PDF, as received. Every role that may read contracts may read it, the auditor too.
 */
class ContractInstrumentDocumentRequest extends WorkspaceScopedRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::View;
    }

    public function contractId(): string
    {
        return $this->routeString('contract');
    }

    public function instrumentId(): string
    {
        return $this->routeString('instrument');
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Signing\Models\Envelope;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * One agreement in a workspace. The envelope is looked up inside the already-resolved
 * workspace, so another workspace's id is a 404 exactly like one that does not exist.
 *
 * Subclasses name the permission their action needs; reading is `view`.
 */
class AgreementRequest extends WorkspaceScopedRequest
{
    private ?Envelope $resolvedEnvelope = null;

    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::View;
    }

    public function envelope(): Envelope
    {
        return $this->resolvedEnvelope ??= Envelope::query()
            ->where('workspace_id', $this->workspace()->getKey())
            ->where('public_id', $this->routeString('envelope'))
            ->with('recipients')
            ->firstOrFail();
    }
}

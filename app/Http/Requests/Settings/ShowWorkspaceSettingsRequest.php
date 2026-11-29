<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * GET /workspaces/{workspace}/settings. Owners and administrators: the roles that may change
 * how the workspace presents itself.
 */
class ShowWorkspaceSettingsRequest extends WorkspaceScopedRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::Update;
    }
}

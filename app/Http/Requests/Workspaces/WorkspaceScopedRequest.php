<?php

declare(strict_types=1);

namespace App\Http\Requests\Workspaces;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Resolution and authorization shared by every signed-in route under `/workspaces/{workspace}`.
 *
 * The same shape as the members and document routes: the workspace is looked up through
 * `Workspace::whereMemberOf()`, so one the caller does not belong to is a 404 rather than a 403
 * that would confirm it exists. A 403 is left for what it describes: a member whose role lacks
 * {@see permission()}.
 */
abstract class WorkspaceScopedRequest extends FormRequest
{
    private ?Workspace $resolvedWorkspace = null;

    /** The permission this route needs in the workspace. */
    abstract protected function permission(): WorkspacePermission;

    public function authorize(): bool
    {
        return Gate::forUser($this->currentUser())->allows($this->permission()->value, $this->workspace());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    public function workspace(): Workspace
    {
        return $this->resolvedWorkspace ??= Workspace::query()
            ->whereMemberOf($this->currentUser())
            ->where('public_id', $this->routeString('workspace'))
            ->firstOrFail();
    }

    public function can(WorkspacePermission $permission): bool
    {
        return Gate::forUser($this->currentUser())->allows($permission->value, $this->workspace());
    }

    public function currentUser(): User
    {
        $user = $this->user();

        if (! $user instanceof User) {
            // The `auth` middleware runs first, so this is unreachable over HTTP; it exists so the
            // failure is loud rather than an authorization check against null.
            throw new RuntimeException('A workspace route ran without an authenticated user.');
        }

        return $user;
    }

    protected function routeString(string $name): string
    {
        $value = $this->route($name);

        if ($value instanceof Workspace) {
            return $value->public_id;
        }

        return is_string($value) ? $value : '';
    }
}

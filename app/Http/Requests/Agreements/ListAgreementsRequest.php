<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Integration\Native\EnvelopeCatalog;
use App\Domain\Integration\Native\Page;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * GET /workspaces/{workspace}/agreements. Every member may see the workspace's agreements; what
 * they may do to one is decided per action.
 */
class ListAgreementsRequest extends WorkspaceScopedRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::View;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'state' => ['sometimes', 'nullable', 'string', 'max:255'],
            'q' => ['sometimes', 'nullable', 'string', 'max:'.EnvelopeCatalog::MAX_SEARCH_LENGTH],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:255'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function stateFilter(): ?string
    {
        $value = $this->query('state');

        return is_string($value) ? $value : null;
    }

    public function search(): ?string
    {
        $value = $this->query('q');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function cursor(): ?string
    {
        $value = $this->query('cursor');

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function limit(): int
    {
        $value = $this->query('limit');

        return is_numeric($value) ? max(1, min((int) $value, Page::MAX_LIMIT)) : Page::DEFAULT_LIMIT;
    }
}

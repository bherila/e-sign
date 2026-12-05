<?php

declare(strict_types=1);

namespace App\Http\Requests\Contracts;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Integration\Native\Page;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * A page of one contract's history, for the contract page. Every role, the auditor included.
 */
class ContractHistoryPageRequest extends WorkspaceScopedRequest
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
            'cursor' => ['sometimes', 'nullable', 'string', 'max:255'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.Page::MAX_LIMIT],
        ];
    }

    public function cursor(): ?string
    {
        $cursor = $this->query('cursor');

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    public function limit(): int
    {
        $limit = $this->query('limit');

        return is_numeric($limit) ? max(1, min((int) $limit, Page::MAX_LIMIT)) : Page::DEFAULT_LIMIT;
    }

    public function contractId(): string
    {
        return $this->routeString('contract');
    }
}

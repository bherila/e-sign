<?php

declare(strict_types=1);

namespace App\Http\Requests\Contracts;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Integration\Native\ContractCatalog;
use App\Domain\Integration\Native\Page;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * GET /workspaces/{workspace}/contracts. Every member may read the workspace's contracts.
 */
class ListContractsRequest extends WorkspaceScopedRequest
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
            'status' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:191'],
            'counterparty' => ['sometimes', 'nullable', 'string', 'max:'.ContractCatalog::MAX_SEARCH_LENGTH],
            'expiring_before' => ['sometimes', 'nullable', 'string', 'max:10'],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:255'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function statusFilter(): ?string
    {
        return $this->stringQuery('status');
    }

    public function reference(): ?string
    {
        return $this->stringQuery('reference');
    }

    public function counterparty(): ?string
    {
        return $this->stringQuery('counterparty');
    }

    public function expiringBefore(): ?string
    {
        return $this->stringQuery('expiring_before');
    }

    public function cursor(): ?string
    {
        return $this->stringQuery('cursor');
    }

    public function limit(): int
    {
        $value = $this->query('limit');

        return is_numeric($value) ? max(1, min((int) $value, Page::MAX_LIMIT)) : Page::DEFAULT_LIMIT;
    }

    private function stringQuery(string $name): ?string
    {
        $value = $this->query($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}

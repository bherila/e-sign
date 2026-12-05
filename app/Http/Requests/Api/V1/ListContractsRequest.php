<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Integration\Native\ContractCatalog;

/**
 * `GET /api/v1/contracts` — the credential's workspace's contracts, newest first.
 *
 * `status` is a comma-separated list; an unknown one is a `422` naming the alternatives
 * (ContractCatalog::parseStatuses). `reference` matches the workspace's contract reference
 * exactly. `counterparty` is a case-insensitive substring of any counterparty's name or address.
 * `expiring_before` is a `Y-m-d` date (ContractCatalog::parseDate).
 */
class ListContractsRequest extends ApiPaginatedRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return parent::rules() + [
            'status' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:191'],
            'counterparty' => ['sometimes', 'nullable', 'string', 'max:'.ContractCatalog::MAX_SEARCH_LENGTH],
            'expiring_before' => ['sometimes', 'nullable', 'string', 'max:10'],
        ];
    }

    /**
     * @return list<ContractStatus>
     */
    public function statuses(): array
    {
        $status = $this->query('status');

        return ContractCatalog::parseStatuses(is_string($status) ? $status : null);
    }

    public function reference(): ?string
    {
        return $this->trimmedQuery('reference');
    }

    public function counterparty(): ?string
    {
        return $this->trimmedQuery('counterparty');
    }

    public function expiringBefore(): ?TermDate
    {
        return ContractCatalog::parseDate($this->trimmedQuery('expiring_before'));
    }

    private function trimmedQuery(string $name): ?string
    {
        $value = $this->query($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}

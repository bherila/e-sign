<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Integration\Native\Page;

/**
 * An agreement's timeline and evidence bundle: the audit trail, for roles that may read it.
 */
class ReadAgreementAuditRequest extends AgreementRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::ReadAudit;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cursor' => ['sometimes', 'nullable', 'string', 'max:255'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function cursor(): ?string
    {
        $value = $this->query('cursor');

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function limit(): int
    {
        $value = $this->query('limit');

        return is_numeric($value) ? max(1, min((int) $value, Page::MAX_LIMIT)) : Page::MAX_LIMIT;
    }
}

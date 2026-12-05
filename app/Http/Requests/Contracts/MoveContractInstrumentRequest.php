<?php

declare(strict_types=1);

namespace App\Http\Requests\Contracts;

use App\Domain\Contracts\Lifecycle\InstrumentMover;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * Moving an instrument from the contract page: the same fields as
 * `POST /api/v1/contracts/{contract}/instruments/{instrument}/move`. The page asks for the other
 * contract's reference or id in one box (`to_contract`); a ULID is taken as an id, anything else
 * as a reference. Owners, admins and senders (`manageContracts`).
 */
class MoveContractInstrumentRequest extends WorkspaceScopedRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageContracts;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'to_contract' => ['required', 'string', 'max:191'],
            'reason' => ['required', 'string', 'max:'.InstrumentMover::MAX_REASON_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'to_contract.required' => 'Name the contract to move it to, by its reference or id.',
            'reason.required' => 'Say why the document is being moved.',
        ];
    }

    public function toContractId(): ?string
    {
        $target = trim((string) $this->validated('to_contract'));

        return preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD', $target) === 1 ? strtoupper($target) : null;
    }

    public function toContractReference(): ?string
    {
        return $this->toContractId() === null ? trim((string) $this->validated('to_contract')) : null;
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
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

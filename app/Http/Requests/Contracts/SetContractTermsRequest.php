<?php

declare(strict_types=1);

namespace App\Http\Requests\Contracts;

use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;

/**
 * POST /workspaces/{workspace}/contracts/{contract}/instruments/{instrument}/terms.
 *
 * Owner, admin and sender; the auditor reads contracts and gets a 403 here. The body is the
 * native API's: `terms` (the fields to set, each a value or null) and `note`, the reason.
 */
class SetContractTermsRequest extends WorkspaceScopedRequest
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
            'terms' => ['required', 'array', 'min:1', 'max:16'],
            'note' => ['required', 'string', 'max:'.TermsRecorder::MAX_NOTE_LENGTH],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function terms(): array
    {
        $terms = $this->validated('terms');

        return is_array($terms) ? $terms : [];
    }

    public function note(): string
    {
        return (string) $this->validated('note');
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

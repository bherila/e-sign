<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Contracts\Lifecycle\NoticeRequest;

/**
 * `POST /api/v1/contracts/{contract}/notices` — record a termination, non-renewal notice or other
 * notice nobody signed. The shape is checked here; what it means is checked by the Contracts
 * module (`Contracts\Lifecycle\NoticeRequest`), so the API and the contract page give one answer.
 * The letter itself is optional: base64 in `document` (at most 4.5 MB), or `document_id`, an upload
 * from `POST /contracts/import/uploads` whose bytes were PUT (up to 50 MB), never both.
 */
class RecordContractNoticeRequest extends ApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', 'max:32'],
            'effective_date' => ['required', 'string', 'max:10'],
            'given_date' => ['sometimes', 'nullable', 'string', 'max:10'],
            'reason' => ['required', 'string', 'max:'.NoticeRequest::MAX_REASON_LENGTH],
            'document' => ['sometimes', 'nullable', 'string'],
            'document_id' => ['sometimes', 'nullable', 'string', 'ulid'],
            'file_name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function noticeInput(): array
    {
        return $this->validated();
    }

    public function contractId(): string
    {
        return $this->routeValue('contract');
    }
}

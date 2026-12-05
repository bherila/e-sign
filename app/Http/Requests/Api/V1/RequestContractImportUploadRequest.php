<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Contracts\Import\ImportedDocuments;

/**
 * `POST /api/v1/contracts/import/uploads` — step one of an upload-first import: say what is
 * coming, get a `document_id` and a signed URL to PUT the bytes to.
 */
class RequestContractImportUploadRequest extends ApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file_name' => ['required', 'string', 'max:255'],
            'file_size' => ['required', 'integer', 'min:1', 'max:'.ImportedDocuments::MAX_BYTES],
            'content_type' => ['sometimes', 'string', 'in:application/pdf'],
        ];
    }

    public function fileName(): string
    {
        return (string) $this->validated('file_name');
    }

    public function fileSize(): int
    {
        return (int) $this->validated('file_size');
    }
}

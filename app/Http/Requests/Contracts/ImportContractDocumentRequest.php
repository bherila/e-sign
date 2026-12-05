<?php

declare(strict_types=1);

namespace App\Http\Requests\Contracts;

use App\Domain\Contracts\Import\ImportedDocuments;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * POST /workspaces/{workspace}/contracts/import — one PDF, multipart, from the import form.
 *
 * Only the file is checked here. Every other field is the native API's import body and is
 * validated by the same parser, so a refusal reads the same on the page and to an integration
 * (App\Domain\Contracts\Import\ImportRequestParser).
 */
class ImportContractDocumentRequest extends WorkspaceScopedRequest
{
    private const FIELDS = [
        'kind', 'restates', 'executed_date', 'effective_date', 'contract_id', 'contract_reference', 'title',
        'counterparties', 'source_system', 'source_id', 'source_hash', 'source_hash_algorithm', 'note',
    ];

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
            'file' => ['required', 'file', 'max:'.intdiv(ImportedDocuments::MAX_BYTES, 1024)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Choose the signed PDF to import.',
            'file.max' => 'The PDF is over the 50 MB limit for an imported document.',
        ];
    }

    /**
     * The import body, without the file.
     *
     * @return array<string, mixed>
     */
    public function importInput(): array
    {
        return $this->only(self::FIELDS);
    }

    public function fileBytes(): string
    {
        $bytes = $this->uploaded()->get();

        if (! is_string($bytes)) {
            throw new RuntimeException('The uploaded file could not be read.');
        }

        return $bytes;
    }

    public function fileName(): ?string
    {
        $name = trim($this->uploaded()->getClientOriginalName());

        return $name === '' ? null : mb_substr($name, 0, 255);
    }

    private function uploaded(): UploadedFile
    {
        $file = $this->file('file');

        if (! $file instanceof UploadedFile) {
            throw new RuntimeException('The import ran without a validated file.');
        }

        return $file;
    }
}

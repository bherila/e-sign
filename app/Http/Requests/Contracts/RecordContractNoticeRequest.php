<?php

declare(strict_types=1);

namespace App\Http\Requests\Contracts;

use App\Domain\Contracts\Import\ImportedDocuments;
use App\Domain\Contracts\Lifecycle\NoticeRequest;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Recording a notice from the contract page: the same fields as
 * `POST /api/v1/contracts/{contract}/notices`, with the letter as an optional uploaded file rather
 * than base64. Owners, admins and senders (`manageContracts`); the auditor gets 403.
 */
class RecordContractNoticeRequest extends WorkspaceScopedRequest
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
        // The same server-side allowlist as every other upload, checked here before the domain
        // reads the bytes; the domain still checks they are a PDF.
        /** @var array<int, string> $mimetypes */
        $mimetypes = config('esign.documents.allowed_mimetypes', ['application/pdf']);

        return [
            'kind' => ['required', 'string', 'max:32'],
            'effective_date' => ['required', 'string', 'max:10'],
            'given_date' => ['sometimes', 'nullable', 'string', 'max:10'],
            'reason' => ['required', 'string', 'max:'.NoticeRequest::MAX_REASON_LENGTH],
            'file' => ['sometimes', 'nullable', 'file', 'mimetypes:'.implode(',', $mimetypes), 'max:'.intdiv(ImportedDocuments::MAX_BYTES, 1024)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Say why the notice was given; it is shown in the contract\'s history.',
            'effective_date.required' => 'Give the day the notice takes effect.',
            'file.max' => 'The PDF is over the 50 MB limit.',
            'file.mimetypes' => 'Only a PDF can be attached as the notice letter. The file you sent is not a PDF.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function noticeInput(): array
    {
        return $this->safe()->only(['kind', 'effective_date', 'given_date', 'reason']);
    }

    public function fileBytes(): ?string
    {
        $file = $this->uploaded();

        if ($file === null) {
            return null;
        }

        $bytes = $file->get();

        if (! is_string($bytes)) {
            throw new RuntimeException('The uploaded file could not be read.');
        }

        return $bytes;
    }

    public function fileName(): ?string
    {
        $name = trim((string) $this->uploaded()?->getClientOriginalName());

        return $name === '' ? null : mb_substr($name, 0, 255);
    }

    public function contractId(): string
    {
        return $this->routeString('contract');
    }

    private function uploaded(): ?UploadedFile
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? $file : null;
    }
}

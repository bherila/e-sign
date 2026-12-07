<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Contracts\Import\ContractImporter;
use App\Domain\Contracts\Import\ImportedDocuments;
use App\Domain\Contracts\Import\ManifestLineResult;
use App\Domain\Integration\Native\ContractCatalog;
use App\Domain\Integration\Native\ContractImportService;
use App\Http\Requests\Api\V1\ContractInstrumentDocumentRequest;
use App\Http\Requests\Api\V1\ImportContractDocumentRequest;
use App\Http\Requests\Api\V1\ImportContractManifestRequest;
use App\Http\Requests\Api\V1\PutContractImportUploadRequest;
use App\Http\Requests\Api\V1\RequestContractImportUploadRequest;
use App\Http\Resources\Api\V1\ImportedDocumentDownload;
use App\Http\Resources\Api\V1\ImportOutcomeResource;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Importing agreements executed somewhere else (docs/contracts/README.md, "Importing"): one
 * document, a manifest of uploaded documents, the upload-first route for large files, and reading
 * an imported document back.
 *
 * An imported document is kept byte for byte and labelled "Imported — not executed here"; it never
 * enters preparation and is never sealed. The rules are the domain's
 * ({@see ContractImporter}).
 */
class ContractImportController extends ApiController
{
    public function __construct(
        private readonly ContractImportService $imports,
        private readonly ImportedDocuments $documents,
        private readonly ContractCatalog $catalog,
    ) {}

    /** `POST /contracts/import`: 201 with what it created or attached, 200 for a repeat. */
    public function store(ImportContractDocumentRequest $request): JsonResponse
    {
        $workspace = $request->workspace();
        $outcome = $this->imports->import($workspace, $request->importInput(), $request->credential(), $request->person());

        return $this->item(
            ImportOutcomeResource::payload($this->catalog, $workspace, $outcome, $request),
            ImportOutcomeResource::status($outcome),
        );
    }

    /** `POST /contracts/import/manifests`: 200 with one result per line, in manifest order. */
    public function manifest(ImportContractManifestRequest $request): JsonResponse
    {
        $results = array_map(
            static fn (ManifestLineResult $result): array => ContractImportService::presentLine($result),
            $this->imports->manifest($request->workspace(), $request->lines(), $request->credential(), $request->person()),
        );

        $summary = ['created' => 0, 'attached' => 0, 'already_imported' => 0, 'error' => 0];

        foreach ($results as $result) {
            $summary[(string) $result['outcome']]++;
        }

        return $this->item(['lines' => $results, 'summary' => $summary]);
    }

    /** `POST /contracts/import/uploads`: step one of upload-first. */
    public function requestUpload(RequestContractImportUploadRequest $request): JsonResponse
    {
        $issued = $this->documents->issue($request->workspace(), $request->credential(), $request->fileName(), $request->fileSize());

        return $this->item([
            'document_id' => $issued['upload']->public_id,
            'upload_url' => $issued['upload_url'],
            'expires_in' => $issued['expires_in'],
            'max_bytes' => ImportedDocuments::MAX_BYTES,
        ], 201);
    }

    /** `PUT {upload_url}`: step two, the raw bytes. */
    public function putUpload(PutContractImportUploadRequest $request): JsonResponse
    {
        $upload = $this->documents->receive($request->uploadId(), $request->body(), $request->header('Content-Type'));

        return $this->item([
            'document_id' => $upload->public_id,
            'file_name' => $upload->file_name,
            'sha256' => $upload->sha256,
            'bytes' => $upload->bytes,
            'usable_until' => $upload->expires_at->toIso8601String(),
        ]);
    }

    /** `GET /contracts/{contract}/instruments/{instrument}/document`: the imported bytes, as received. */
    public function document(ContractInstrumentDocumentRequest $request): StreamedResponse
    {
        return ImportedDocumentDownload::response($this->imports->document($request->workspace(), $request->contractId(), $request->instrumentId()));
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Contracts\Import\ManifestImporter;
use App\Domain\Contracts\Import\ManifestReader;

/**
 * `POST /api/v1/contracts/import/manifests` — many uploaded documents at once.
 *
 * JSON, `{"lines": [ ... ]}` with each line shaped like the body of `POST /contracts/import`
 * naming its document by `document_id`; or CSV (`Content-Type: text/csv`), one line per row under a
 * header row ({@see ManifestReader}). Each line is validated on its own by the importer, so one bad
 * line is reported in the results rather than refusing the manifest; only the envelope is checked
 * here.
 */
class ImportContractManifestRequest extends ApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->isCsv()) {
            return [];
        }

        return [
            'lines' => ['required', 'array', 'list', 'max:'.ManifestImporter::MAX_LINES],
            'lines.*' => ['array'],
        ];
    }

    public function isCsv(): bool
    {
        return str_starts_with(strtolower(trim((string) $this->header('Content-Type'))), 'text/csv');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function lines(): array
    {
        if ($this->isCsv()) {
            return ManifestReader::fromCsv((string) $this->getContent());
        }

        /** @var list<array<string, mixed>> $lines */
        $lines = array_values((array) $this->input('lines', []));

        return $lines;
    }
}

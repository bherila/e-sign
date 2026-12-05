<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Contracts\Import\ImportRequestParser;

/**
 * `POST /api/v1/contracts/import` — import one document executed somewhere else.
 *
 * The rules are the domain's own ({@see ImportRequestParser::rules()}), shared with every manifest
 * line and the web form; what a rule table cannot express is refused by the parser, keyed by field
 * the same way.
 */
class ImportContractDocumentRequest extends ApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ImportRequestParser::rules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ImportRequestParser::messages();
    }

    /**
     * @return array<string, mixed>
     */
    public function importInput(): array
    {
        return $this->validated();
    }
}

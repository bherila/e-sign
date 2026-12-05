<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use LogicException;

/**
 * `PUT` to an import upload's `upload_url` — step two: the file's raw bytes.
 *
 * No API key: the URL is the capability, and the route's `signed` middleware has verified it
 * before this runs. It names one upload and nothing else, and expires
 * fifteen minutes after it was issued.
 */
class PutContractImportUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    public function uploadId(): string
    {
        $value = $this->route('upload');

        return is_string($value) ? $value : '';
    }

    /**
     * @return resource
     */
    public function body()
    {
        try {
            $stream = $this->getContent(true);
        } catch (LogicException) {
            $stream = fopen('php://temp', 'r+b');

            if ($stream !== false) {
                fwrite($stream, (string) $this->getContent());
                rewind($stream);
            }
        }

        return is_resource($stream) ? $stream : fopen('php://memory', 'rb');
    }
}

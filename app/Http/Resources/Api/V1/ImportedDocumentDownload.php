<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ImportedRecord;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An imported document as a download, for the native API and the contracts page alike: the bytes
 * exactly as received, streamed (docs/BLOB_STORAGE.md rule 1), with our digest and the label in
 * headers so a copy saved to disk can still be told apart from a PDF executed here.
 */
final class ImportedDocumentDownload
{
    /**
     * @param  array{contract: Contract, record: ImportedRecord, stream: resource}  $found
     */
    public static function response(array $found): StreamedResponse
    {
        $record = $found['record'];
        $stream = $found['stream'];
        $filename = $record->downloadFilename($found['contract']->title);

        return new StreamedResponse(
            static function () use ($stream): void {
                fpassthru($stream);
                fclose($stream);
            },
            200,
            [
                'Content-Type' => 'application/pdf',
                'Content-Length' => (string) $record->bytes,
                'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $filename),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
                'Referrer-Policy' => 'no-referrer',
                'X-Document-Sha256' => $record->sha256,
                'X-Esign-Source' => 'imported; not executed here',
            ],
        );
    }
}

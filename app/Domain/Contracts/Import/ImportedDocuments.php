<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use App\Domain\Contracts\Models\ContractImportUpload;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStorageKey;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Finalization\Exceptions\ArtifactStorageException;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Identity\Models\Workspace;
use Carbon\CarbonImmutable;
use finfo;
use Illuminate\Contracts\Config\Repository;
use Throwable;

/**
 * Where imported PDFs are kept, and the upload-first route to them.
 *
 * The bytes are stored exactly as received under {@see ArtifactStorageKey::imported()} —
 * content-addressed, scoped by workspace, outside the envelope artifact root — through the same
 * {@see ArtifactStore} as an executed PDF, which writes and reads back before anything refers to
 * the key. Nothing here parses, renders or repairs a PDF: an imported document never enters
 * preparation, so the preflight that refuses an already-signed upload never sees it. The one check
 * is that the bytes are a PDF — they start with `%PDF-` and sniff as one ({@see guardPdf()}) — so
 * a JSON file, an image or an HTML page is not kept as an agreement.
 *
 * ## Upload-first
 *
 * The native API's shape for large files, as in the Firma facade's `POST /documents`: ask for an
 * upload (`issue`), PUT the raw bytes to the signed URL (`receive`), then name the upload by
 * `document_id`. The URL is an application route, signed and expiring; nothing is presigned
 * (docs/BLOB_STORAGE.md rule 1). An upload is used by one import, and expires
 * {@see UPLOAD_USABLE_HOURS} hours after it was requested.
 */
final readonly class ImportedDocuments
{
    /** The largest document either route takes: 50 MB, as on the facade's upload. */
    public const MAX_BYTES = 52_428_800;

    public const UPLOAD_URL_TTL_MINUTES = 15;

    public const UPLOAD_USABLE_HOURS = 24;

    /** Route the upload's bytes are PUT to. A contract with routes/api.php. */
    public const CONTENT_ROUTE = 'api.v1.contracts.import.uploads.content';

    public function __construct(
        private ArtifactStore $store,
        private Repository $config,
    ) {}

    /**
     * Store a whole document held in memory, and say where it is.
     *
     * @throws InvalidImport when the bytes are not a PDF or are too large.
     */
    public function store(Workspace $workspace, string $bytes): StoredDocument
    {
        self::guardPdf($bytes);

        $sha256 = hash('sha256', $bytes);
        $key = ArtifactStorageKey::imported($workspace->public_id, $sha256);
        $disk = $this->disk();

        $this->store->putVerified($disk, $key, $bytes, $sha256);

        return new StoredDocument($disk, $key->value, $sha256, strlen($bytes));
    }

    /**
     * Store the bytes again if their object is missing. For an import that wrote them before its
     * record could protect them.
     */
    public function ensureStored(Workspace $workspace, string $bytes): void
    {
        $key = ArtifactStorageKey::imported($workspace->public_id, hash('sha256', $bytes));

        if (! $this->store->exists($this->disk(), $key->value)) {
            $this->store->putVerified($this->disk(), $key, $bytes, hash('sha256', $bytes));
        }
    }

    /**
     * A read stream over stored bytes, for a download or a digest.
     *
     * @return resource
     *
     * @throws ArtifactStorageException
     */
    public function readStream(StoredDocument $stored)
    {
        return $this->store->readStream($stored->disk, $stored->path);
    }

    /**
     * Step one of upload-first: an upload to PUT the bytes to.
     *
     * @return array{upload: ContractImportUpload, upload_url: string, expires_in: int}
     *
     * @throws InvalidImport
     */
    public function issue(Workspace $workspace, ?ServiceCredential $credential, string $fileName, int $fileSize): array
    {
        if ($fileSize < 1 || $fileSize > self::MAX_BYTES) {
            throw InvalidImport::field('file_size', 'file_size must be between 1 and '.self::MAX_BYTES.' bytes (50 MB).');
        }

        $now = CarbonImmutable::now();
        $upload = new ContractImportUpload([
            'workspace_id' => $workspace->getKey(),
            'service_credential_id' => $credential?->getKey(),
            'file_name' => mb_substr(trim($fileName), 0, 255),
            'declared_bytes' => $fileSize,
            'expires_at' => $now->addHours(self::UPLOAD_USABLE_HOURS),
        ]);
        $upload->save();

        $url = app('url')->temporarySignedRoute(
            self::CONTENT_ROUTE,
            $now->addMinutes(self::UPLOAD_URL_TTL_MINUTES),
            ['upload' => $upload->public_id],
        );

        return ['upload' => $upload, 'upload_url' => $url, 'expires_in' => self::UPLOAD_URL_TTL_MINUTES * 60];
    }

    /**
     * Step two: the bytes, PUT to the signed URL. The signature has been checked by the route;
     * what is checked here is what it cannot know — the upload is still waiting and unexpired, and
     * the bytes are a PDF no larger than was declared.
     *
     * @param  resource  $body
     *
     * @throws ImportRefused
     * @throws InvalidImport
     */
    public function receive(string $uploadId, $body, ?string $contentType): ContractImportUpload
    {
        $upload = ContractImportUpload::query()->where('public_id', $uploadId)->first();

        if (! $upload instanceof ContractImportUpload || $upload->isExpired()) {
            throw self::uploadNotFound($uploadId);
        }

        if ($upload->uploaded_at !== null) {
            throw self::alreadyReceived($upload);
        }

        $type = strtolower(trim(explode(';', (string) $contentType)[0]));

        if ($type !== '' && $type !== 'application/pdf' && $type !== 'application/octet-stream') {
            throw InvalidImport::field('content_type', 'Send the file with Content-Type: application/pdf.');
        }

        $bytes = self::readAtMost($body, $upload->declared_bytes);

        if ($bytes === null) {
            throw InvalidImport::field('file_size', 'The file is larger than the '.$upload->declared_bytes.' bytes declared as file_size when the upload was requested.');
        }

        self::guardPdf($bytes);

        // Claimed before the bytes are stored, so two PUTs racing on one URL cannot both record
        // a document. A failure before the row says where the bytes are releases the claim, so a
        // client whose PUT hit a storage fault can retry the same URL.
        $now = CarbonImmutable::now();
        $claimed = ContractImportUpload::query()
            ->whereKey($upload->getKey())
            ->whereNull('uploaded_at')
            ->update(['uploaded_at' => $now, 'updated_at' => $now]);

        if ($claimed !== 1) {
            throw self::alreadyReceived($upload);
        }

        try {
            $workspace = Workspace::query()->findOrFail($upload->workspace_id);
            $stored = $this->store($workspace, $bytes);
        } catch (Throwable $failure) {
            ContractImportUpload::query()->whereKey($upload->getKey())->whereNull('sha256')->update(['uploaded_at' => null]);

            throw $failure;
        }

        ContractImportUpload::query()->whereKey($upload->getKey())->update([
            'disk' => $stored->disk,
            'path' => $stored->path,
            'sha256' => $stored->sha256,
            'bytes' => $stored->bytes,
            'updated_at' => CarbonImmutable::now(),
        ]);

        return $upload->refresh();
    }

    /**
     * A finished, unused, unexpired upload in this workspace.
     *
     * @throws ImportRefused `not_found`, the same for every reason it is not usable.
     */
    public function usableUpload(Workspace $workspace, string $uploadId): ContractImportUpload
    {
        $upload = ContractImportUpload::query()->inWorkspace($workspace)->where('public_id', $uploadId)->first();

        if (! $upload instanceof ContractImportUpload
            || $upload->isExpired()
            || $upload->consumed_at !== null
            || ! $upload->hasBytes()) {
            throw self::uploadNotFound($uploadId);
        }

        return $upload;
    }

    /**
     * The upload's bytes, checked to still be in storage and to still be the bytes received:
     * retention or an operator may have removed a content-addressed object after the PUT, and an
     * import must never record a document it does not hold.
     *
     * @throws ImportRefused `upload_state`, naming the upload, when the bytes are gone or changed.
     */
    public function storedUpload(ContractImportUpload $upload): StoredDocument
    {
        $stored = new StoredDocument((string) $upload->disk, (string) $upload->path, (string) $upload->sha256, (int) $upload->bytes);

        try {
            $intact = $this->store->exists($stored->disk, $stored->path)
                && hash_equals($stored->sha256, $this->store->digestOf($stored->disk, $stored->path));
        } catch (ArtifactStorageException) {
            $intact = false;
        }

        if (! $intact) {
            throw new ImportRefused(
                ImportRefused::UPLOAD_STATE,
                'The file of upload "'.$upload->public_id.'" is no longer in storage as it was received, so it cannot be '
                .'imported. Request a new upload and send the file again.',
                ['document_id' => $upload->public_id],
            );
        }

        return $stored;
    }

    /**
     * The digest of an upload in this workspace whatever its state, for telling a repeated import
     * from a conflicting one. Null when there is no such upload or it never received its bytes.
     */
    public function digestOfUpload(Workspace $workspace, string $uploadId): ?string
    {
        $upload = ContractImportUpload::query()->inWorkspace($workspace)->where('public_id', $uploadId)->first();

        return $upload instanceof ContractImportUpload ? $upload->sha256 : null;
    }

    /**
     * Use an upload, once. Inside the import's transaction, so an import that rolls back leaves it
     * usable and two imports racing for one upload cannot both have it.
     *
     * @throws ImportRefused
     */
    public function consume(ContractImportUpload $upload): void
    {
        $now = CarbonImmutable::now();
        $claimed = ContractImportUpload::query()
            ->whereKey($upload->getKey())
            ->whereNull('consumed_at')
            ->update(['consumed_at' => $now, 'updated_at' => $now]);

        if ($claimed !== 1) {
            throw self::uploadNotFound($upload->public_id);
        }
    }

    public static function uploadNotFound(string $uploadId): ImportRefused
    {
        return ImportRefused::notFound(
            'upload',
            'No usable upload "'.$uploadId.'" exists in this workspace. An upload is used by one import and expires '
            .self::UPLOAD_USABLE_HOURS.' hours after it was requested; upload the file again.',
        );
    }

    private function disk(): string
    {
        return (string) $this->config->get('esign.documents.disk');
    }

    private static function alreadyReceived(ContractImportUpload $upload): ImportRefused
    {
        return new ImportRefused(
            ImportRefused::UPLOAD_STATE,
            'This upload has already received its file. Request a new upload to send another.',
            ['document_id' => $upload->public_id],
        );
    }

    /**
     * The one check on the bytes, for every route in: the inline body, the page's multipart upload
     * and the upload-first PUT (and so every manifest line, which names such an upload).
     *
     * The file must *start* with `%PDF-`, as the sealing validator and the draft sandbox require,
     * and its content must sniff as a type on `esign.documents.allowed_mimetypes` — the same
     * allowlist as document intake, checked against the bytes, never against a declared type. A
     * header found further in is not enough: an HTML page carrying `%PDF-` is not an agreement.
     *
     * @throws InvalidImport
     */
    private static function guardPdf(string $bytes): void
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw InvalidImport::field('document', 'The document is larger than the '.self::MAX_BYTES.'-byte (50 MB) limit.');
        }

        if (! str_starts_with($bytes, '%PDF-')) {
            throw InvalidImport::field('document', 'The document is not a PDF: it does not start with a %PDF- header.');
        }

        /** @var list<string> $allowed */
        $allowed = (array) config('esign.documents.allowed_mimetypes', ['application/pdf']);
        $sniffed = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        if (! is_string($sniffed) || ! in_array($sniffed, $allowed, true)) {
            throw InvalidImport::field('document', 'The document is not a PDF: its content reads as '.(is_string($sniffed) ? $sniffed : 'an unknown type').'.');
        }
    }

    /**
     * Read the body up to `$limit` bytes, never more than one chunk past it.
     *
     * @param  resource  $body
     * @return string|null Null when the body is longer than `$limit`.
     */
    private static function readAtMost($body, int $limit): ?string
    {
        $bytes = '';

        while (! feof($body)) {
            $chunk = fread($body, 1_048_576);

            if ($chunk === false) {
                break;
            }

            $bytes .= $chunk;

            if (strlen($bytes) > $limit) {
                return null;
            }
        }

        return $bytes;
    }
}

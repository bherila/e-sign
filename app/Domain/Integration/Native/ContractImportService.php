<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use App\Domain\Contracts\Import\ContractImporter;
use App\Domain\Contracts\Import\ImportedDocuments;
use App\Domain\Contracts\Import\ImportOutcome;
use App\Domain\Contracts\Import\ImportRequestParser;
use App\Domain\Contracts\Import\ManifestImporter;
use App\Domain\Contracts\Import\ManifestLineResult;
use App\Domain\Contracts\Import\StoredDocument;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ImportedRecord;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;

/**
 * Importing from the native API and the contracts pages alike, and reading an imported document
 * back.
 *
 * The rules are the domain's ({@see ContractImporter}, {@see ManifestImporter}); this names the
 * actor — the credential, or the signed-in person — and shapes what the two surfaces answer with,
 * so an import reads the same to an integration and to a person.
 */
final readonly class ContractImportService
{
    /** The source system of a document imported from the contracts page without one. */
    public const PAGE_SOURCE_SYSTEM = 'web-upload';

    public function __construct(
        private ContractImporter $importer,
        private ManifestImporter $manifests,
        private ImportedDocuments $documents,
        private ContractCatalog $catalog,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function import(Workspace $workspace, array $input, ?ServiceCredential $credential = null, ?User $person = null): ImportOutcome
    {
        return $this->importer->import($workspace, ImportRequestParser::parse($input), self::actor($credential, $person));
    }

    /**
     * An import from the contracts page: one PDF uploaded as a file by a signed-in person.
     *
     * A person importing a scan seldom has a source system's id for it, so both source fields may
     * be left out: the system is then {@see PAGE_SOURCE_SYSTEM} and the id the document's own
     * SHA-256. Uploading the same file again is then the same import — a repeat, or a conflict
     * naming what differs — rather than a second copy of it.
     *
     * @param  array<string, mixed>  $input
     */
    public function importFile(Workspace $workspace, array $input, string $bytes, ?string $fileName, User $person): ImportOutcome
    {
        $input['source_system'] = self::filled($input['source_system'] ?? null) ?? self::PAGE_SOURCE_SYSTEM;
        $input['source_id'] = self::filled($input['source_id'] ?? null) ?? hash('sha256', $bytes);
        $input['file_name'] = self::filled($input['file_name'] ?? null) ?? $fileName;

        return $this->importer->import(
            $workspace,
            ImportRequestParser::parse($input, allowInline: true, file: $bytes),
            self::actor(null, $person),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<ManifestLineResult>
     */
    public function manifest(Workspace $workspace, array $lines, ?ServiceCredential $credential = null, ?User $person = null): array
    {
        return $this->manifests->import($workspace, $lines, self::actor($credential, $person));
    }

    /**
     * One manifest line's result, as the API reports it.
     *
     * @return array<string, mixed>
     */
    public static function presentLine(ManifestLineResult $result): array
    {
        $line = [
            'line' => $result->line,
            'source' => $result->source,
        ];

        if ($result->outcome !== null) {
            return $line + [
                'outcome' => $result->outcome->outcome,
                'contract_id' => $result->outcome->contract->public_id,
                'instrument_id' => $result->outcome->instrument->public_id,
                'imported_record_id' => $result->outcome->record->public_id,
                'verification' => $result->outcome->record->verification->value,
            ];
        }

        $error = ApiErrorMap::translate($result->error ?? new \RuntimeException('No outcome.'));

        if ($result->error !== null && ! ApiErrorMap::isExpectedRefusal($result->error)) {
            report($result->error);
        }

        return $line + ['outcome' => 'error', 'error' => $error->toArray()['error']];
    }

    /**
     * The imported document of one instrument, for a download.
     *
     * @return array{contract: Contract, record: ImportedRecord, stream: resource}
     *
     * @throws ApiException `not_found` for an instrument outside the workspace, one signed here, or
     *                      one whose bytes retention has removed.
     */
    public function document(Workspace $workspace, string $contractId, string $instrumentId): array
    {
        $contract = $this->catalog->find($workspace, $contractId);

        $instrument = $contract->instruments->first(
            static fn (ContractInstrument $candidate): bool => $candidate->public_id === $instrumentId,
        ) ?? throw ApiException::notFound('instrument');

        $record = $instrument->importedRecord ?? throw ApiException::of(
            ErrorCode::NotFound,
            'That instrument was signed here, not imported; its executed PDF is an artifact of its envelope.',
        );

        if ($record->bytesPurged()) {
            throw ApiException::of(
                ErrorCode::NotFound,
                'Retention removed this imported document after its contract ended. Its record, digest included, remains.',
            );
        }

        return ['contract' => $contract, 'record' => $record, 'stream' => $this->documents->readStream(StoredDocument::of($record))];
    }

    private static function filled(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public static function actor(?ServiceCredential $credential, ?User $person): AuditActor
    {
        if ($person !== null) {
            return AuditActor::user($person);
        }

        return $credential === null
            ? AuditActor::system('integration.native')
            : AuditActor::system('integration.native credential '.$credential->prefix);
    }
}

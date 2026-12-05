<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Terms\TermDate;

/**
 * One document to import, validated and normalised ({@see ImportRequestParser}).
 *
 * The document is either inline (`inlineBytes`) or a finished upload (`documentId`), never both.
 * The contract is named by `contractId` or `contractReference`, or neither for an original that
 * starts a new contract; `title` and `counterparties` are used only when the import starts one.
 */
final readonly class ImportRequest
{
    /**
     * @param  list<array{name: string|null, email: string|null}>  $counterparties
     * @param  array<string, string|null>  $terms  Keyed by term field, values already canonical.
     */
    public function __construct(
        public InstrumentKind $kind,
        public bool $restates,
        public TermDate $executedOn,
        public ?TermDate $effectiveOn,
        public ?string $contractId,
        public ?string $contractReference,
        public ?string $title,
        public array $counterparties,
        public ?string $inlineBytes,
        public ?string $documentId,
        public ?string $fileName,
        public string $sourceSystem,
        public string $sourceId,
        public ?string $sourceHash,
        public ?string $sourceHashAlgorithm,
        public array $terms,
        public ?string $note,
    ) {}

    /**
     * The request with the contract's title and counterparties filled in, for a manifest line
     * that shares a contract reference with a line that names them.
     *
     * @param  list<array{name: string|null, email: string|null}>  $counterparties
     */
    public function withContractDetails(?string $title, array $counterparties): self
    {
        return new self(
            $this->kind,
            $this->restates,
            $this->executedOn,
            $this->effectiveOn,
            $this->contractId,
            $this->contractReference,
            $this->title ?? $title,
            $this->counterparties === [] ? $counterparties : $this->counterparties,
            $this->inlineBytes,
            $this->documentId,
            $this->fileName,
            $this->sourceSystem,
            $this->sourceId,
            $this->sourceHash,
            $this->sourceHashAlgorithm,
            $this->terms,
            $this->note,
        );
    }

    /**
     * What this import is, in a canonical form: everything that decides what it creates, and
     * nothing that is only commentary (the note) or only transport (inline or upload, the file
     * name). Two requests with equal fingerprints are the same import.
     *
     * @return array<string, mixed>
     */
    public function fingerprint(string $documentSha256): array
    {
        $terms = $this->terms;
        ksort($terms);

        return [
            'document_sha256' => $documentSha256,
            'kind' => $this->kind->value,
            'restates' => $this->restates,
            'executed_date' => $this->executedOn->value,
            'effective_date' => $this->effectiveOn?->value,
            'contract_id' => $this->contractId,
            'contract_reference' => $this->contractReference,
            'title' => $this->title,
            'counterparties' => $this->counterparties,
            'source_hash' => $this->sourceHash,
            'source_hash_algorithm' => $this->sourceHashAlgorithm,
            'terms' => $terms,
        ];
    }

    /**
     * The fields on which two fingerprints differ, by name.
     *
     * Compared key by key after sorting, never as encoded JSON: MySQL stores a JSON object with
     * its keys reordered, so a stored fingerprint never reads back in the order it was written.
     *
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $second
     * @return list<string>
     */
    public static function differences(array $first, array $second): array
    {
        $names = array_unique(array_merge(array_keys($first), array_keys($second)));
        sort($names);
        $differ = [];

        foreach ($names as $name) {
            if (self::canonical($first[$name] ?? null) !== self::canonical($second[$name] ?? null)) {
                $differ[] = (string) $name;
            }
        }

        return $differ;
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}

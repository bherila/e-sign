<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use App\Domain\Contracts\Models\ImportedRecord;
use RuntimeException;

/**
 * Internal to {@see ContractImporter}: the same source was imported by a concurrent request after
 * this one looked and before it took the contract's lock. Thrown to leave the transaction before
 * anything is written; the importer answers it as a repeat, or as a conflict if the details differ.
 * Never reaches a caller.
 */
final class ImportedMeanwhile extends RuntimeException
{
    public function __construct(public readonly ImportedRecord $record)
    {
        parent::__construct('The source was imported by a concurrent request.');
    }
}

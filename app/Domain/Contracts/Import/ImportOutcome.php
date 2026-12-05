<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ImportedRecord;

/**
 * What one import did: started a contract, attached to one, or found the same import already
 * done and changed nothing.
 */
final readonly class ImportOutcome
{
    /** A new contract was started, with this document as its first instrument. */
    public const CREATED = 'created';

    /** The document was attached to a contract that already existed. */
    public const ATTACHED = 'attached';

    /** The same source was imported before, as the same thing. Nothing was written. */
    public const ALREADY_IMPORTED = 'already_imported';

    public function __construct(
        public string $outcome,
        public Contract $contract,
        public ContractInstrument $instrument,
        public ImportedRecord $record,
    ) {}

    public function changedAnything(): bool
    {
        return $this->outcome !== self::ALREADY_IMPORTED;
    }
}

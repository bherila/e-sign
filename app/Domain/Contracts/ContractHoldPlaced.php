<?php

declare(strict_types=1);

namespace App\Domain\Contracts;

use App\Domain\Contracts\Models\Contract;

/**
 * A hold placed on a contract, and what it could not preserve.
 *
 * A contract hold covers every instrument, so it is placed even when some instrument's bytes are
 * already beyond saving: refusing would leave the rest unprotected. What it must not do is let a
 * reader believe those are preserved too. `notPreserved` names each one — an envelope whose
 * bytes the blob purge had committed to destroying before the hold landed, or an imported
 * document whose bytes retention had already removed — and the same list is on the audit event.
 */
final readonly class ContractHoldPlaced
{
    /**
     * @param  list<string>  $notPreserved  One sentence per instrument the hold cannot keep.
     */
    public function __construct(
        public Contract $contract,
        public array $notPreserved,
    ) {}
}

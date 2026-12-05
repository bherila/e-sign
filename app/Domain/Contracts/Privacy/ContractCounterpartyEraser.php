<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Privacy;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Evidence\Contracts\RecipientContactCopies;

/**
 * Reaches a privacy erasure into contract counterparties.
 *
 * A contract's counterparties are copied, as plain text, from the signers of the envelope that
 * created it. When one of those signers is erased the copy is the same personal data under
 * another name, so it gets the same tombstones as the recipient row. Only contracts with an
 * instrument from that envelope are touched, and only the entry whose address matches: the
 * other parties, and the same mailbox on unrelated contracts, are left alone.
 *
 * The contract's own history (instruments, audit events) carries no contact details, so there
 * is nothing else to rewrite.
 */
final readonly class ContractCounterpartyEraser implements RecipientContactCopies
{
    public function erase(int $envelopeId, string $previousEmail, string $tombstoneName, string $tombstoneEmail): array
    {
        $needle = mb_strtolower(trim($previousEmail));

        if ($needle === '') {
            return [];
        }

        // Two locking reads rather than one query with a subquery. A locking read returns the
        // latest committed rows, but a subquery under FOR UPDATE is a plain snapshot read on
        // MySQL and MariaDB, and could miss a contract the recorder committed while this
        // erasure waited on the recipient row (see ContractRecorder::lockedRecipientsOf()).
        $contractIds = ContractInstrument::query()
            ->where('envelope_id', $envelopeId)
            ->lockForUpdate()
            ->pluck('contract_id')
            ->all();

        if ($contractIds === []) {
            return [];
        }

        $contracts = Contract::query()
            ->whereKey(array_values(array_unique($contractIds)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $rewritten = false;

        foreach ($contracts as $contract) {
            $changed = false;
            $parties = [];

            foreach ($contract->counterparties as $party) {
                if (mb_strtolower(trim((string) ($party['email'] ?? ''))) === $needle) {
                    $party = ['name' => $tombstoneName, 'email' => $tombstoneEmail];
                    $changed = true;
                }

                $parties[] = $party;
            }

            if ($changed) {
                // The saving hook rebuilds `counterparty_search` from the new list, so the
                // erased address stops matching a search too.
                $contract->counterparties = $parties;
                $contract->save();
                $rewritten = true;
            }
        }

        return $rewritten ? ['contracts.counterparties', 'contracts.counterparty_search'] : [];
    }
}

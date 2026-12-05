<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Privacy;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractInstrumentMove;
use App\Domain\Evidence\Contracts\RecipientContactCopies;

/**
 * Reaches a privacy erasure into contract counterparties.
 *
 * A contract's counterparties are copied, as plain text, from the signers of the envelope that
 * created it. When one of those signers is erased the copy is the same personal data under
 * another name, so it gets the same tombstones as the recipient row. Only contracts that hold, or
 * held before a move, an instrument from that envelope are touched, and only the entry whose address matches: the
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

        $contracts = $this->lockedContractsOf($envelopeId);

        if ($contracts === []) {
            return [];
        }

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

    /**
     * Every contract that holds, or once held, an instrument from this envelope, locked in id
     * order. A contract created by the envelope keeps its copy of the counterparties when its
     * instrument is moved elsewhere, so the move history is followed as well as where the
     * instrument is now.
     *
     * Contracts are locked before instrument rows, the order a move takes them in, so the two
     * cannot wait on each other. The contracts are found first without locks, then the
     * instruments and moves are read again with locking reads, which return the latest committed
     * rows (a subquery under FOR UPDATE would be a plain snapshot read on MySQL and MariaDB, and
     * could miss a contract the recorder committed while this erasure waited on the recipient
     * row; see ContractRecorder::lockedRecipientsOf()). A contract that only that second read
     * reveals is locked too, and the reads repeat until they name nothing new.
     *
     * @return list<Contract>
     */
    private function lockedContractsOf(int $envelopeId): array
    {
        $locked = [];
        $wanted = $this->contractIdsOf($envelopeId, false);

        // At least one locking read, even when the first read found nothing.
        do {
            $new = array_values(array_diff($wanted, array_keys($locked)));
            sort($new);

            if ($new !== []) {
                foreach (Contract::query()->whereKey($new)->orderBy('id')->lockForUpdate()->get() as $contract) {
                    $locked[(int) $contract->getKey()] = $contract;
                }

                // Ids that no longer resolve to a contract are not waited on again.
                foreach ($new as $id) {
                    $locked[$id] ??= null;
                }
            }

            $wanted = array_values(array_unique([...$wanted, ...$this->contractIdsOf($envelopeId, true)]));
        } while (array_diff($wanted, array_keys($locked)) !== []);

        ksort($locked);

        return array_values(array_filter($locked));
    }

    /**
     * @return list<int>
     */
    private function contractIdsOf(int $envelopeId, bool $locking): array
    {
        $instruments = ContractInstrument::query()->where('envelope_id', $envelopeId);

        if ($locking) {
            $instruments->lockForUpdate();
        }

        $rows = $instruments->get(['id', 'contract_id']);

        if ($rows->isEmpty()) {
            return [];
        }

        $moves = ContractInstrumentMove::query()->whereIn('instrument_id', $rows->pluck('id')->all());

        if ($locking) {
            $moves->sharedLock();
        }

        $ids = [
            ...$rows->pluck('contract_id')->all(),
            ...$moves->pluck('from_contract_id')->all(),
        ];

        return array_values(array_unique(array_map(static fn (mixed $id): int => (int) $id, $ids)));
    }
}

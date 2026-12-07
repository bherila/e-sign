<?php

declare(strict_types=1);

namespace App\Domain\Contracts;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Evidence\Retention\Exceptions\RetentionRefused;
use App\Domain\Evidence\Retention\LegalHold;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Places and releases a legal hold on a whole contract.
 *
 * The same restriction, with the same limits, as {@see LegalHold} on one envelope: a column every
 * deletion path consults and a pair of audit events, not bucket-enforced legal hold and not WORM.
 * What it adds is scope: a hold on the contract covers every instrument's envelope, including
 * ones attached after the hold was placed, because the deletion paths ask through
 * `Evidence\Contracts\RetentionAnchors` at the moment they run rather than copying the hold onto
 * each envelope.
 *
 * Placing twice and releasing nothing are refused, and a reason is required both ways, for the
 * reasons {@see LegalHold} gives.
 *
 * Placing and releasing take the contract's row lock, the lock every retention path that
 * destroys an instrument's bytes holds while it decides (the blob purge, through
 * `RetentionAnchors::lockFor()`, and the imported-document purge). So a hold either lands first
 * and is seen, or waits for a destruction already decided and then says, in its result and its
 * audit event, which instruments it cannot preserve (docs/operations/retention.md, "How
 * retention and preservation are serialized").
 */
final readonly class ContractLegalHold
{
    public const PLACED = 'contracts.legal_hold.placed';

    public const RELEASED = 'contracts.legal_hold.released';

    public function __construct(
        private AuditRecorder $audit,
        private ConnectionInterface $db,
        private LegalHold $envelopeHolds,
    ) {}

    /**
     * @throws RetentionRefused
     */
    public function place(Contract $contract, string $reason, AuditActor $actor): ContractHoldPlaced
    {
        $reason = $this->normalizeReason($reason);

        return $this->db->transaction(function () use ($contract, $reason, $actor): ContractHoldPlaced {
            // The lock first, so every read below — on MySQL and MariaDB the first plain read
            // fixes the snapshot — comes after any destruction that held it has committed.
            $locked = $this->lock($contract);
            $this->assertNotHeld($locked);

            $placedAt = CarbonImmutable::now();

            // Conditional, so it holds where the lock compiles to nothing.
            $placed = $this->db->table('contracts')
                ->where('id', $locked->getKey())
                ->whereNull('legal_hold_at')
                ->update([
                    'legal_hold_at' => $placedAt->toDateTimeString(),
                    'legal_hold_reason' => $reason,
                    'legal_hold_by' => $actor->label,
                    'updated_at' => $placedAt->toDateTimeString(),
                ]);

            if ($placed !== 1) {
                $this->assertNotHeld($this->lock($contract));

                throw new RetentionRefused(sprintf('Contract %s changed while the hold was being placed; try again.', $contract->public_id));
            }

            $contract->setRawAttributes($this->lock($contract)->getAttributes(), true);
            $notPreserved = $this->notPreserved($contract);

            $this->audit->record($actor, self::PLACED, $contract, [
                'contract' => $contract->public_id,
                'workspace_id' => $contract->workspace_id,
                'reason' => $reason,
                'held_by' => $contract->legal_hold_by,
                'placed_at' => $placedAt->toIso8601String(),
                'not_preserved' => $notPreserved,
            ]);

            return new ContractHoldPlaced($contract, $notPreserved);
        });
    }

    /**
     * @throws RetentionRefused
     */
    public function release(Contract $contract, string $reason, AuditActor $actor): Contract
    {
        $reason = $this->normalizeReason($reason);

        return $this->db->transaction(function () use ($contract, $reason, $actor): Contract {
            $locked = $this->lock($contract);

            if (! $locked->isUnderLegalHold()) {
                throw new RetentionRefused(sprintf(
                    'Contract %s is not under legal hold, so there is nothing to release.',
                    $contract->public_id,
                ));
            }

            $heldSince = $locked->legal_hold_at;
            $heldReason = $locked->legal_hold_reason;
            $heldBy = $locked->legal_hold_by;
            $releasedAt = CarbonImmutable::now();

            $released = $this->db->table('contracts')
                ->where('id', $locked->getKey())
                ->whereNotNull('legal_hold_at')
                ->update([
                    'legal_hold_at' => null,
                    'legal_hold_reason' => null,
                    'legal_hold_by' => null,
                    'updated_at' => $releasedAt->toDateTimeString(),
                ]);

            if ($released !== 1) {
                throw new RetentionRefused(sprintf('Contract %s was released by somebody else while this release was being made.', $contract->public_id));
            }

            $contract->setRawAttributes($this->lock($contract)->getAttributes(), true);

            $this->audit->record($actor, self::RELEASED, $contract, [
                'contract' => $contract->public_id,
                'workspace_id' => $contract->workspace_id,
                'reason' => $reason,
                'held_since' => $heldSince?->toIso8601String(),
                'held_reason' => $heldReason,
                'held_by' => $heldBy,
                'released_at' => $releasedAt->toIso8601String(),
            ]);

            return $contract;
        });
    }

    private function lock(Contract $contract): Contract
    {
        return Contract::query()->whereKey($contract->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * @throws RetentionRefused
     */
    private function assertNotHeld(Contract $locked): void
    {
        if ($locked->isUnderLegalHold()) {
            throw new RetentionRefused(sprintf(
                'Contract %s has been under legal hold since %s (%s). Release it before placing a new '
                .'hold; overwriting the existing one would destroy the record of when preservation '
                .'was first required.',
                $locked->public_id,
                $locked->legal_hold_at?->toIso8601String() ?? 'an unrecorded time',
                $locked->legal_hold_reason ?? 'no reason recorded',
            ));
        }
    }

    /**
     * The instruments this hold cannot preserve, one sentence each: an envelope whose bytes the
     * blob purge has committed to destroying, and an imported document whose bytes are gone.
     *
     * @return list<string>
     */
    private function notPreserved(Contract $contract): array
    {
        $instruments = $this->db->table('contract_instruments')
            ->leftJoin('contract_imported_records', 'contract_imported_records.id', '=', 'contract_instruments.imported_record_id')
            ->where('contract_instruments.contract_id', $contract->getKey())
            ->orderBy('contract_instruments.sequence')
            ->get([
                'contract_instruments.envelope_id',
                'contract_imported_records.public_id as record_public_id',
                'contract_imported_records.bytes_purged_at',
            ]);

        $envelopeIds = $instruments->pluck('envelope_id')
            ->filter(static fn (mixed $id): bool => $id !== null)
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        $sentences = [];

        foreach ($this->envelopeHolds->destructionBegunAmong($envelopeIds) as $publicId => $decidedAt) {
            $sentences[] = sprintf(
                'envelope %s: the blob purge committed to destroying its bytes at %s, before this hold, and they cannot be preserved',
                $publicId,
                $decidedAt,
            );
        }

        foreach ($instruments as $instrument) {
            if ($instrument->record_public_id !== null && $instrument->bytes_purged_at !== null) {
                $sentences[] = sprintf(
                    'imported document %s: its bytes were removed by retention at %s, before this hold',
                    $instrument->record_public_id,
                    CarbonImmutable::parse((string) $instrument->bytes_purged_at)->toIso8601String(),
                );
            }
        }

        return $sentences;
    }

    /**
     * @throws RetentionRefused
     */
    private function normalizeReason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new RetentionRefused(
                'A legal hold needs a reason. An unexplained hold is one the next operator cannot '
                .'safely release, and an unexplained release is one nobody can distinguish from a '
                .'mistake.',
            );
        }

        return mb_substr($reason, 0, LegalHold::MAX_REASON_LENGTH);
    }
}

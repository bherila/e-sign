<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Retention;

use App\Domain\Evidence\Contracts\RetentionAnchors;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * Contracts as retention anchors: the executed-document window counts from a contract's end,
 * and a contract's legal hold covers every instrument's envelope.
 *
 * An envelope is anchored when it is the source of an instrument. It is then:
 *
 * - **retained** while its contract has not ended (`ended_at` is null), or ended on or after
 *   the cutoff. The status refresh sets `ended_at` when the contract's terms say it expired or
 *   was terminated, and clears it if a correction puts it back in force; a contract with no
 *   terms, or with no fixed end, never ends, so its envelopes are kept indefinitely.
 * - **held** while its contract carries `legal_hold_at`.
 *
 * An envelope that is the source of no instrument is not anchored and retention treats it
 * exactly as it did before contracts existed.
 *
 * Correlated `NOT EXISTS` subqueries rather than plucking ids into PHP, for the reason the
 * sweeper gives for its own: on a mature deployment the list is the whole table, and an `IN`
 * clause that size is slow and, past the engine's placeholder limit, an error.
 */
final readonly class ContractRetentionAnchors implements RetentionAnchors
{
    public function __construct(private ConnectionInterface $db) {}

    public function whereReleased(Builder $envelopes, CarbonImmutable $cutoff): Builder
    {
        return $envelopes->whereNotExists(fn (Builder $query) => $this->instrumentsOf($query)
            ->where(static fn (Builder $keeps) => $keeps
                ->whereNotNull('contracts.legal_hold_at')
                ->orWhereNull('contracts.ended_at')
                ->orWhere('contracts.ended_at', '>=', $cutoff->toDateTimeString())));
    }

    public function whereHeld(Builder $envelopes): Builder
    {
        return $envelopes->whereExists(fn (Builder $query) => $this->instrumentsOf($query)
            ->whereNotNull('contracts.legal_hold_at'));
    }

    public function retentionReason(int $envelopeId, CarbonImmutable $cutoff): ?string
    {
        $contract = $this->contractOf($envelopeId);

        if ($contract === null) {
            return null;
        }

        if ($contract->ended_at === null) {
            return sprintf('it belongs to contract %s, which has not ended', $contract->public_id);
        }

        $endedAt = CarbonImmutable::parse((string) $contract->ended_at);

        if ($endedAt->greaterThanOrEqualTo($cutoff)) {
            return sprintf(
                'it belongs to contract %s, which ended %s, inside the retention window',
                $contract->public_id,
                $endedAt->toIso8601String(),
            );
        }

        return null;
    }

    public function holdReason(int $envelopeId): ?string
    {
        $contract = $this->contractOf($envelopeId);

        if ($contract === null || $contract->legal_hold_at === null) {
            return null;
        }

        return sprintf(
            'contract %s is under legal hold%s',
            $contract->public_id,
            $contract->legal_hold_reason === null || $contract->legal_hold_reason === ''
                ? ''
                : ' ('.$contract->legal_hold_reason.')',
        );
    }

    public function lockFor(int $envelopeId): void
    {
        $contractIds = $this->db->table('contract_instruments')
            ->where('envelope_id', $envelopeId)
            ->pluck('contract_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($contractIds === []) {
            return;
        }

        // In id order, the order every other writer of several contracts takes them in
        // (InstrumentMover, ImportedRecordRetention).
        $this->db->table('contracts')->whereIn('id', $contractIds)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /**
     * The instruments naming the outer query's envelope, joined to their contracts.
     */
    private function instrumentsOf(Builder $query): Builder
    {
        return $query->from('contract_instruments')
            ->join('contracts', 'contracts.id', '=', 'contract_instruments.contract_id')
            ->whereColumn('contract_instruments.envelope_id', 'envelopes.id');
    }

    /**
     * Inside a transaction, a locking read. Every retention path that asks inside one has taken
     * {@see lockFor()} first, and on MySQL or MariaDB a plain read there could answer from a
     * snapshot taken before a hold or a correction it waited for had committed; a locking read
     * answers from the latest committed row, and taking it after the contract lock keeps the
     * contracts-then-instruments order. Outside a transaction (a plan, a pre-check) there is no
     * snapshot to be stale and no reason to lock.
     */
    private function contractOf(int $envelopeId): ?stdClass
    {
        $query = $this->db->table('contract_instruments')
            ->join('contracts', 'contracts.id', '=', 'contract_instruments.contract_id')
            ->where('contract_instruments.envelope_id', $envelopeId);

        if ($this->db->transactionLevel() > 0) {
            $query->sharedLock();
        }

        /** @var stdClass|null $row */
        $row = $query->first([
            'contracts.public_id',
            'contracts.ended_at',
            'contracts.legal_hold_at',
            'contracts.legal_hold_reason',
        ]);

        return $row;
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Contracts\History;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Terms\ContractClock;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Contracts\Terms\TermsSnapshot;
use Illuminate\Database\Eloquent\Collection;

/**
 * Where an instrument goes in a contract's history, and closing the gap one leaves.
 *
 * The terms fold reads instruments in `sequence` order, so every way an instrument arrives —
 * imported, attached when an envelope sent against the contract completes, recorded as a notice,
 * moved in from another contract — puts it **in date order**: after every instrument executed
 * earlier, or on the same day and effective no later, so a tie keeps the order they were attached
 * in. The instruments after it move up one.
 *
 * Both directions write one row at a time in an order that never puts two instruments on the
 * same `(contract_id, sequence)` — highest first when making room, lowest first when closing a
 * gap — because MySQL and MariaDB check a unique index row by row, not at the end of a
 * multi-row `UPDATE`. Call inside the transaction that changes the history, holding the
 * contract's row lock.
 */
final readonly class InstrumentPlacement
{
    public function __construct(private ContractClock $clock) {}

    /**
     * Make room for an instrument executed and effective on these dates.
     *
     * @return array{int, array<string, array{from: int, to: int}>} The sequence to give it, and
     *                                                              the instruments renumbered,
     *                                                              by public id.
     */
    public function makeRoom(Contract $contract, TermDate $executed, ?TermDate $effective): array
    {
        /** @var Collection<int, ContractInstrument> $instruments */
        $instruments = ContractInstrument::query()->where('contract_id', $contract->getKey())->orderBy('sequence')->get();
        $timezone = $this->clock->timezone();
        $key = [$executed->value, ($effective ?? $executed)->value];
        $after = 0;

        foreach ($instruments as $instrument) {
            $executedOn = TermsSnapshot::executedDateOf($instrument, $timezone);
            $effectiveOn = TermsSnapshot::effectiveDateOf($instrument, $timezone) ?? $executedOn;
            $theirs = [$executedOn->value ?? '', $effectiveOn->value ?? ''];

            if ($theirs <= $key) {
                $after = max($after, $instrument->sequence);
            }
        }

        $position = $after + 1;
        $renumbered = [];

        foreach ($instruments->sortByDesc('sequence') as $instrument) {
            if ($instrument->sequence < $position) {
                continue;
            }

            ContractInstrument::query()->whereKey($instrument->getKey())->update(['sequence' => $instrument->sequence + 1]);
            $renumbered[$instrument->public_id] = ['from' => $instrument->sequence, 'to' => $instrument->sequence + 1];
        }

        return [$position, $renumbered];
    }

    /**
     * Where an existing instrument would go, by its own dates.
     *
     * @return array{TermDate, TermDate|null}
     */
    public function datesOf(ContractInstrument $instrument): array
    {
        $timezone = $this->clock->timezone();
        $executed = TermsSnapshot::executedDateOf($instrument, $timezone)
            ?? TermDate::fromInstant($instrument->attached_at, $timezone);

        return [$executed, $instrument->effective_at === null ? null : TermsSnapshot::effectiveDateOf($instrument, $timezone)];
    }

    /**
     * Close the gap an instrument left at `$sequence`, so the history still counts from 1.
     *
     * @return array<string, array{from: int, to: int}> The instruments renumbered, by public id.
     */
    public function closeGap(Contract $contract, int $sequence): array
    {
        $renumbered = [];

        $later = ContractInstrument::query()
            ->where('contract_id', $contract->getKey())
            ->where('sequence', '>', $sequence)
            ->orderBy('sequence')
            ->get();

        foreach ($later as $instrument) {
            ContractInstrument::query()->whereKey($instrument->getKey())->update(['sequence' => $instrument->sequence - 1]);
            $renumbered[$instrument->public_id] = ['from' => $instrument->sequence, 'to' => $instrument->sequence - 1];
        }

        return $renumbered;
    }
}

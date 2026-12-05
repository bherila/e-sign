<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Lifecycle;

use App\Domain\Contracts\History\HistoryFlags;
use App\Domain\Contracts\History\InstrumentPlacement;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractInstrumentMove;
use App\Domain\Contracts\Status\ContractStatusRefresher;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Moves an instrument attached to the wrong contract to the right one, in the same workspace.
 *
 * ## An event, not an edit
 *
 * The instrument row is rewritten — its `contract_id`, and its `sequence`, because it goes into
 * the other contract **in date order** ({@see InstrumentPlacement}) — but nothing is lost:
 *
 * - an append-only {@see ContractInstrumentMove} keeps where it was, at which position, where it
 *   went, who moved it, when and why;
 * - each side gets an audit event on its own subject (`contracts.instrument_moved_out` on the
 *   source, `contracts.instrument_moved_in` on the target), so both histories show it;
 * - the instrument's terms are not copied or rewritten: they belong to the document and follow it,
 *   because effective terms are read through the instruments a contract holds now
 *   (`ContractTerm::forContract()`), while each entry still records the contract it was set on.
 *
 * ## Afterwards
 *
 * The instruments left behind close up, so the source still counts from 1. Both contracts' flags
 * are re-evaluated and both statuses refreshed — terms, status and flags all recomputed from what
 * each now holds. A source left with nothing is kept, never deleted, and flagged `no_documents`.
 *
 * ## Refused
 *
 * - while **either** contract is under legal hold: a hold preserves a contract as it stands, and
 *   moving an instrument out of (or into) a held contract changes what the hold covers;
 * - into the contract it is already in;
 * - across workspaces: the caller resolves both contracts inside one workspace, and this checks
 *   again.
 *
 * Both contracts are locked in id order, so two moves in opposite directions cannot deadlock.
 * Authorization is the caller's.
 */
final readonly class InstrumentMover
{
    public const MOVED_OUT = 'contracts.instrument_moved_out';

    public const MOVED_IN = 'contracts.instrument_moved_in';

    public const MAX_REASON_LENGTH = 1000;

    public function __construct(
        private ConnectionInterface $db,
        private InstrumentPlacement $placement,
        private HistoryFlags $flags,
        private ContractStatusRefresher $refresher,
        private AuditRecorder $audit,
    ) {}

    /**
     * @throws ContractChangeRefused
     * @throws InvalidContractChange
     */
    public function move(ContractInstrument $instrument, Contract $target, string $reason, AuditActor $actor): ContractInstrumentMove
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw InvalidContractChange::field('reason', 'Say why the document is being moved; the reason stays in both contracts\' histories.');
        }

        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw InvalidContractChange::field('reason', 'The reason may be at most '.self::MAX_REASON_LENGTH.' characters.');
        }

        return $this->db->transaction(function () use ($instrument, $target, $reason, $actor): ContractInstrumentMove {
            // Contracts first, in id order, and only then instrument rows: the order every writer
            // of a contract's instruments takes them in (terms, attaching, renumbering). Moving
            // renumbers instruments in both contracts, so two moves in opposite directions that
            // each held their own instrument first could wait on each other forever.
            $named = (int) $instrument->contract_id;
            $ids = [$named, (int) $target->getKey()];
            sort($ids);
            $contracts = Contract::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            /** @var ContractInstrument $locked */
            $locked = ContractInstrument::query()->whereKey($instrument->getKey())->lockForUpdate()->firstOrFail();

            // Moved by someone else since the caller found it: this request was about the
            // contract it named, so it is refused rather than applied from another one.
            if ((int) $locked->contract_id !== $named) {
                throw new ContractChangeRefused(
                    ContractChangeRefused::MOVED,
                    'This document was moved to another contract while this move was being made. Open the contract it is in now and move it from there.',
                    ['instrument_id' => $locked->public_id],
                );
            }

            /** @var Contract|null $from */
            $from = $contracts->get((int) $locked->contract_id);
            /** @var Contract|null $to */
            $to = $contracts->get((int) $target->getKey());

            if ($from === null || $to === null || (int) $from->workspace_id !== (int) $to->workspace_id) {
                throw ContractChangeRefused::notFound('contract', 'No contract with that id exists in this workspace.');
            }

            if ($from->is($to)) {
                throw new ContractChangeRefused(
                    ContractChangeRefused::SAME_CONTRACT,
                    'That document is already in this contract.',
                    ['contract_id' => $to->public_id, 'instrument_id' => $locked->public_id],
                );
            }

            foreach ([$from, $to] as $held) {
                if ($held->isUnderLegalHold()) {
                    throw new ContractChangeRefused(
                        ContractChangeRefused::LEGAL_HOLD,
                        sprintf(
                            'Contract %s is under legal hold, which keeps its documents where they are. Release the hold '
                            .'before moving a document %s it.',
                            $held->reference ?? $held->public_id,
                            $held->is($from) ? 'out of' : 'into',
                        ),
                        ['contract_id' => $held->public_id, 'instrument_id' => $locked->public_id],
                    );
                }
            }

            $fromSequence = $locked->sequence;
            [$executed, $effective] = $this->placement->datesOf($locked);
            [$toSequence, $renumberedIn] = $this->placement->makeRoom($to, $executed, $effective);

            ContractInstrument::query()->whereKey($locked->getKey())->update([
                'contract_id' => $to->getKey(),
                'sequence' => $toSequence,
                'updated_at' => CarbonImmutable::now(),
            ]);

            $renumberedOut = $this->placement->closeGap($from, $fromSequence);
            $now = CarbonImmutable::now();

            $move = ContractInstrumentMove::query()->create([
                'instrument_id' => $locked->getKey(),
                'from_contract_id' => $from->getKey(),
                'to_contract_id' => $to->getKey(),
                'from_sequence' => $fromSequence,
                'to_sequence' => $toSequence,
                'reason' => $reason,
                'moved_by_type' => $actor->type,
                'moved_by_id' => $actor->id,
                'moved_by_label' => $actor->label,
                'moved_at' => $now,
            ]);

            $detail = [
                'move' => $move->public_id,
                'instrument' => $locked->public_id,
                'kind' => $locked->kind->value,
                'source' => $locked->source->value,
                'from_contract' => $from->public_id,
                'from_contract_title' => $from->title,
                'from_sequence' => $fromSequence,
                'to_contract' => $to->public_id,
                'to_contract_title' => $to->title,
                'to_sequence' => $toSequence,
                'reason' => $reason,
            ];

            $this->audit->record($actor, self::MOVED_OUT, $from, ['contract' => $from->public_id, 'renumbered' => $renumberedOut] + $detail);
            $this->audit->record($actor, self::MOVED_IN, $to, ['contract' => $to->public_id, 'renumbered' => $renumberedIn] + $detail);

            foreach ([$from, $to] as $contract) {
                $this->flags->apply($contract, $actor);
                $this->refresher->refresh($contract, null, $actor);
            }

            return $move;
        });
    }
}

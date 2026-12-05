<?php

declare(strict_types=1);

namespace App\Domain\Contracts;

use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\InstrumentSource;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Evidence\Retention\RecipientEraser;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Preparation\Schema\RecipientDesignation;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeRecipient;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Turns a completed envelope into a contract with an `original` instrument.
 *
 * The only writer of contracts today. Two callers share it, so they cannot disagree about what
 * a completion means: the job queued after an envelope's completion commits
 * ({@see Jobs\RecordEnvelopeContract}), and `esign:contracts:backfill`, which covers envelopes
 * completed before this module existed and any completion whose job was lost.
 *
 * ## Idempotent by construction
 *
 * `contract_instruments.envelope_id` is unique. A second call for the same envelope finds the
 * instrument and returns it; two racing calls both try to insert, one wins, and the loser's
 * transaction rolls back whole — contract row and audit events with it — and it returns the
 * winner's. Re-running finalization, redelivering the job, and running the backfill any number
 * of times therefore leave exactly one contract per envelope.
 *
 * ## What is copied, and what is not
 *
 * The title, and the signers' and approvers' names and addresses as plain text. Not `cc`
 * recipients: they received a copy and are not parties. Counterparties are a snapshot, never a
 * link to recipient rows — an imported contract has counterparties and no recipients at all,
 * and a later correction to a recipient does not rewrite who the contract was with.
 *
 * Envelopes sent as an amendment, renewal, or termination of an existing contract will attach
 * to it here instead of starting a new one; until that exists every completion is an original.
 */
final readonly class ContractRecorder
{
    public const CONTRACT_CREATED = 'contracts.contract_created';

    public const INSTRUMENT_ATTACHED = 'contracts.instrument_attached';

    public function __construct(
        private ConnectionInterface $db,
        private AuditRecorder $audit,
    ) {}

    /**
     * The instrument this envelope is the source of, creating its contract the first time.
     *
     * Returns null for an envelope that has not completed: only an executed agreement is an
     * instrument, and "not yet" is not an error the caller can act on.
     */
    public function recordCompletedEnvelope(Envelope $envelope, AuditActor $actor): ?ContractInstrument
    {
        if ($envelope->state !== EnvelopeState::Completed || $envelope->completed_at === null) {
            return null;
        }

        $existing = $this->instrumentFor($envelope);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return $this->db->transaction(fn (): ContractInstrument => $this->create($envelope, $actor));
        } catch (UniqueConstraintViolationException $race) {
            // Another worker recorded the same envelope between the lookup and the insert. Its
            // row is the one; this transaction rolled back without leaving anything behind.
            return $this->instrumentFor($envelope) ?? throw $race;
        }
    }

    private function instrumentFor(Envelope $envelope): ?ContractInstrument
    {
        return ContractInstrument::query()
            ->where('envelope_id', $envelope->getKey())
            ->with('contract')
            ->first();
    }

    private function create(Envelope $envelope, AuditActor $actor): ContractInstrument
    {
        $contract = new Contract([
            'workspace_id' => $envelope->workspace_id,
            'title' => $envelope->title,
            'counterparties' => self::counterpartiesOf($this->lockedRecipientsOf($envelope)),
            'status' => ContractStatus::Active,
            'flags' => null,
        ]);
        $contract->save();

        $instrument = new ContractInstrument([
            'contract_id' => $contract->getKey(),
            'sequence' => 1,
            'kind' => InstrumentKind::Original,
            'restates' => false,
            'source' => InstrumentSource::Envelope,
            'envelope_id' => $envelope->getKey(),
            'executed_at' => $envelope->completed_at,
            'effective_at' => null,
            'attached_by_type' => $actor->type,
            'attached_by_id' => $actor->id,
            'attached_by_label' => $actor->label,
            'attached_at' => CarbonImmutable::now(),
        ]);
        $instrument->save();

        $this->audit->record($actor, self::CONTRACT_CREATED, $contract, [
            'contract' => $contract->public_id,
            'workspace_id' => $contract->workspace_id,
            'title' => $contract->title,
            'status' => $contract->status->value,
            'from_envelope' => $envelope->public_id,
        ]);

        $this->audit->record($actor, self::INSTRUMENT_ATTACHED, $instrument, [
            'contract' => $contract->public_id,
            'instrument' => $instrument->public_id,
            'kind' => $instrument->kind->value,
            'restates' => $instrument->restates,
            'source' => $instrument->source->value,
            'envelope' => $envelope->public_id,
            'sequence' => $instrument->sequence,
            'executed_at' => $instrument->executed_at?->toIso8601String(),
        ]);

        return $instrument->setRelation('contract', $contract);
    }

    /**
     * The envelope's recipients, read inside this transaction and locked until it commits.
     *
     * Never `$envelope->recipients`: a caller (the backfill loads a whole chunk at once) may
     * have loaded that before a privacy erasure committed, and copying it would put the erased
     * name and address back into the contract after the erasure looked for contracts to scrub
     * and found none.
     *
     * The lock is what serializes this with {@see RecipientEraser},
     * which rewrites the recipient row (taking its row lock) and then, in the same transaction,
     * scrubs the contracts copied from that envelope:
     *
     * - If the erasure gets there first, this read waits for it to commit and then sees the
     *   tombstones, because a locking read returns the latest committed row.
     * - If this gets there first, the erasure's update waits until the contract and its
     *   instrument are committed, and its scrub — locking reads too — then finds and rewrites
     *   them.
     *
     * @return iterable<EnvelopeRecipient>
     */
    private function lockedRecipientsOf(Envelope $envelope): iterable
    {
        return EnvelopeRecipient::query()
            ->where('envelope_id', $envelope->getKey())
            ->orderBy('order_index')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * The signers and approvers, in signing order, as plain text. A party listed twice under
     * the same name and address is one counterparty.
     *
     * @param  iterable<EnvelopeRecipient>  $recipients
     * @return list<array{name: string|null, email: string|null}>
     */
    private static function counterpartiesOf(iterable $recipients): array
    {
        $parties = [];

        foreach ($recipients as $recipient) {
            if ($recipient->designation === RecipientDesignation::Cc) {
                continue;
            }

            $name = trim((string) $recipient->name);
            $email = trim((string) $recipient->email);
            $party = ['name' => $name === '' ? null : $name, 'email' => $email === '' ? null : $email];

            $parties[mb_strtolower(($party['name'] ?? '')."\0".($party['email'] ?? ''))] = $party;
        }

        return array_values($parties);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Contracts;

use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\InstrumentSource;
use App\Domain\Contracts\Enums\TermField;
use App\Domain\Contracts\History\HistoryFlags;
use App\Domain\Contracts\History\InstrumentPlacement;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractEnvelopeLink;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Status\ContractStatusRefresher;
use App\Domain\Contracts\Terms\ContractClock;
use App\Domain\Contracts\Terms\FieldValueTerms;
use App\Domain\Contracts\Terms\InvalidContractTerms;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Contracts\Terms\TermsRecorder;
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
 * Turns a completed envelope into an instrument: an `original` starting a contract of its own, or,
 * for an envelope sent against an existing contract, the kind it was sent as, attached there.
 *
 * Two callers share it, so they cannot disagree about what a completion means: the job queued after an envelope's completion commits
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
 * ## Sent against a contract
 *
 * An envelope with a {@see ContractEnvelopeLink} ({@see Lifecycle\EnvelopeContractLinks}) does not
 * start a contract. Under that contract's row lock it is attached as the kind it was sent as, in
 * date order ({@see InstrumentPlacement}), with the effective date the sender gave. A termination
 * sent with an effective date also records it as the termination's effective date, through
 * {@see TermsRecorder} like every other term; if the contract's terms have since made that date
 * impossible, the instrument is attached all the same, the term is not, and the refusal is
 * audited (`contracts.envelope_terms_not_applied`) for a person to record by hand. The history
 * flags are re-evaluated and the status refreshed, so a signed termination or non-renewal notice
 * reads through at once.
 *
 * A legal hold on the contract does not stop the attachment: a hold forbids deleting, and the
 * hold covers the new instrument the moment it exists. The contract's retention window counts
 * from its end as before; this envelope's own completion is recent, so it is kept at least as
 * long as the window.
 *
 * ## Terms from signed field values
 *
 * An envelope created from a template whose fields carry term roles (issue #230) knows which
 * field's value is which term. In the same transaction as the attachment — as an original, sent
 * against a contract, or fallen back — those values are recorded as a term entry credited to the
 * new instrument ({@see applyFieldTerms()}), so a later instrument's values override earlier ones
 * field by field like any other terms. Nothing about them can stop the attachment: what cannot be
 * recorded is skipped and audited. The backfill records through here too, and envelopes completed
 * before roles existed carry none, so for them nothing changes.
 *
 * If the contract is no longer in the envelope's workspace when it completes, the agreement is
 * still recorded — never dropped — as a contract of its own, with the kind it was sent as, a note
 * saying why, and a `contracts.envelope_link_fell_back` audit event; having no original, the new
 * contract is flagged `original_not_on_file`.
 */
final readonly class ContractRecorder
{
    public const CONTRACT_CREATED = 'contracts.contract_created';

    public const INSTRUMENT_ATTACHED = 'contracts.instrument_attached';

    public const LINK_FELL_BACK = 'contracts.envelope_link_fell_back';

    public const TERMS_NOT_APPLIED = 'contracts.envelope_terms_not_applied';

    /** The note on every term entry read from an envelope's fields. */
    public const FIELD_VALUES_NOTE = 'From signed field values.';

    public function __construct(
        private ConnectionInterface $db,
        private AuditRecorder $audit,
        private InstrumentPlacement $placement,
        private HistoryFlags $flags,
        private ContractStatusRefresher $refresher,
        private TermsRecorder $terms,
        private ContractClock $clock,
        private FieldValueTerms $fieldTerms,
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
            return $this->db->transaction(fn (): ContractInstrument => $this->record($envelope, $actor));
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

    private function record(Envelope $envelope, AuditActor $actor): ContractInstrument
    {
        // A locking read, like the contract's below. On MySQL and MariaDB under REPEATABLE READ
        // the first plain read fixes the snapshot every later plain read in the transaction sees;
        // taken here, before waiting for the contract, placement, flags and the status refresh
        // would read the instruments and terms as they were before a change that committed
        // while this waited, and could write an old status and `ended_at` back over it. Locking
        // reads establish no snapshot, so the first plain read comes after the contract lock.
        $link = ContractEnvelopeLink::query()->where('envelope_id', $envelope->getKey())->lockForUpdate()->first();

        if ($link === null) {
            $instrument = $this->create($envelope, $actor);
            /** @var Contract $contract */
            $contract = $instrument->contract;

            if ($this->applyFieldTerms($envelope, $contract, $instrument, $actor, null)) {
                $this->flags->apply($contract, $actor);
                $this->refresher->refresh($contract, null, $actor);
                $instrument->setRelation('contract', $contract->refresh());
            }

            return $instrument;
        }

        $contract = Contract::query()
            ->whereKey($link->contract_id)
            ->where('workspace_id', $envelope->workspace_id)
            ->lockForUpdate()
            ->first();

        if ($contract === null) {
            return $this->fallBack($envelope, $link, $actor);
        }

        // Another worker may have attached it while this one waited for the lock.
        return $this->instrumentFor($envelope) ?? $this->attach($envelope, $contract, $link, $actor);
    }

    private function attach(Envelope $envelope, Contract $contract, ContractEnvelopeLink $link, AuditActor $actor): ContractInstrument
    {
        $effective = TermDate::tryParse($link->effectiveDate());
        $executed = TermDate::fromInstant($envelope->completed_at ?? CarbonImmutable::now(), $this->clock->timezone());

        [$sequence, $renumbered] = $this->placement->makeRoom($contract, $executed, $effective);

        $instrument = new ContractInstrument([
            'contract_id' => $contract->getKey(),
            'sequence' => $sequence,
            'kind' => $link->kind,
            'restates' => $link->restates,
            'source' => InstrumentSource::Envelope,
            'envelope_id' => $envelope->getKey(),
            'executed_at' => $envelope->completed_at,
            'effective_at' => $effective?->midnight(),
            'attached_by_type' => $actor->type,
            'attached_by_id' => $actor->id,
            'attached_by_label' => $actor->label,
            'attached_at' => CarbonImmutable::now(),
        ]);
        $instrument->save();

        $this->audit->record($actor, self::INSTRUMENT_ATTACHED, $instrument, [
            'contract' => $contract->public_id,
            'instrument' => $instrument->public_id,
            'kind' => $instrument->kind->value,
            'restates' => $instrument->restates,
            'source' => $instrument->source->value,
            'envelope' => $envelope->public_id,
            'envelope_title' => $envelope->title,
            'sent_against' => true,
            'sequence' => $instrument->sequence,
            'renumbered' => $renumbered,
            'executed_at' => $instrument->executed_at?->toIso8601String(),
            'effective_at' => $instrument->effective_at?->toIso8601String(),
        ]);

        if ($instrument->kind === InstrumentKind::Termination && $effective !== null) {
            try {
                // Not refreshed here: the field values below may change the terms again, and the
                // status is refreshed once, after both, so no status in between is published.
                $this->terms->set(
                    $instrument,
                    [TermField::TerminationEffectiveDate->value => $effective->value],
                    'The effective date the termination was sent with.',
                    $actor,
                    refresh: false,
                );
            } catch (InvalidContractTerms $refused) {
                $this->audit->record($actor, self::TERMS_NOT_APPLIED, $contract, [
                    'contract' => $contract->public_id,
                    'instrument' => $instrument->public_id,
                    'envelope' => $envelope->public_id,
                    'terms' => [TermField::TerminationEffectiveDate->value => $effective->value],
                    'errors' => $refused->errors,
                ]);
            }
        }

        $this->applyFieldTerms($envelope, $contract, $instrument, $actor, $effective);

        $this->flags->apply($contract, $actor);
        $this->refresher->refresh($contract, null, $actor);

        return $instrument->setRelation('contract', $contract->refresh());
    }

    /**
     * The contract the envelope was sent against is not in its workspace any more. Record the
     * agreement anyway, as a contract of its own, and say why.
     */
    private function fallBack(Envelope $envelope, ContractEnvelopeLink $link, AuditActor $actor): ContractInstrument
    {
        $instrument = $this->create(
            $envelope,
            $actor,
            $link->kind,
            $link->restates,
            TermDate::tryParse($link->effectiveDate()),
            sprintf(
                'Sent as %s %s of a contract that was no longer in this workspace when it completed, so it was '
                .'recorded as a contract of its own. Move it if it belongs elsewhere.',
                in_array($link->kind, [InstrumentKind::Amendment, InstrumentKind::Original, InstrumentKind::Other], true) ? 'an' : 'a',
                mb_strtolower($link->kind->label()),
            ),
        );
        /** @var Contract $contract */
        $contract = $instrument->contract;

        $this->audit->record($actor, self::LINK_FELL_BACK, $contract, [
            'contract' => $contract->public_id,
            'instrument' => $instrument->public_id,
            'envelope' => $envelope->public_id,
            'kind' => $link->kind->value,
            'reason' => 'contract_unavailable',
        ]);

        $this->applyFieldTerms($envelope, $contract, $instrument, $actor, TermDate::tryParse($link->effectiveDate()));

        $this->flags->apply($contract, $actor);
        $this->refresher->refresh($contract, null, $actor);

        return $instrument->setRelation('contract', $contract->refresh());
    }

    /**
     * Record the terms the envelope's fields carry through their term roles (issue #230), credited
     * to the instrument the envelope just became. Returns whether the envelope had any roles.
     *
     * Never stops the attachment. A field left empty, a value that does not read as its term, and
     * a combination {@see TermsRecorder} refuses are each skipped, the rest recorded, and one
     * `contracts.envelope_terms_not_applied` event (with `source: field_values`) lists every term
     * skipped, the field it came from, and why.
     *
     * **Explicit input wins.** When the sender gave an effective date while sending against a
     * contract, that date is the instrument's effective date and, for a termination, its
     * termination effective date; a field whose role says either is not recorded beside it
     * (skipped as `explicit_input`), so the two can never disagree.
     *
     * A refusal names the fields at fault; only those of them the fields carried are dropped and
     * the rest tried again ({@see culprits()}), so an end before the effective date loses the end
     * and keeps the effective date, and a notice period beside them is recorded either way. Each
     * round drops at least one term, so it ends.
     */
    private function applyFieldTerms(
        Envelope $envelope,
        Contract $contract,
        ContractInstrument $instrument,
        AuditActor $actor,
        ?TermDate $explicitEffective,
    ): bool {
        $reading = $this->fieldTerms->read($envelope);

        if ($reading->isEmpty()) {
            return false;
        }

        $values = $reading->values;
        $fields = $reading->fields;
        $skipped = $reading->skipped;

        if ($explicitEffective !== null) {
            foreach ([TermField::EffectiveDate, TermField::TerminationEffectiveDate] as $governed) {
                if (! array_key_exists($governed->value, $values)) {
                    continue;
                }

                $skipped[] = FieldValueTerms::skip($governed, $fields[$governed->value], FieldValueTerms::EXPLICIT_INPUT, sprintf(
                    'The agreement was sent with an effective date of %s, which wins over field "%s".',
                    $explicitEffective->value,
                    $fields[$governed->value],
                ));
                unset($values[$governed->value], $fields[$governed->value]);
            }
        }

        while ($values !== []) {
            try {
                // The caller applies the flags and refreshes the status once, after this.
                $this->terms->set($instrument, $values, self::FIELD_VALUES_NOTE, $actor, null, $fields, refresh: false);

                break;
            } catch (InvalidContractTerms $refused) {
                $culprits = self::culprits($refused, array_keys($values));

                foreach ($culprits as $term => $reasons) {
                    $skipped[] = FieldValueTerms::skip($term, $fields[$term], FieldValueTerms::REFUSED, implode(' ', $reasons));
                    unset($values[$term], $fields[$term]);
                }
            }
        }

        if ($skipped !== []) {
            $terms = [];
            $errors = [];

            foreach ($skipped as $skip) {
                $terms[$skip['term']] = $skip['field_id'];
                $errors[$skip['term']][] = $skip['message'];
            }

            $this->audit->record($actor, self::TERMS_NOT_APPLIED, $contract, [
                'contract' => $contract->public_id,
                'instrument' => $instrument->public_id,
                'envelope' => $envelope->public_id,
                'source' => 'field_values',
                'terms' => $terms,
                'errors' => $errors,
                'skipped' => $skipped,
            ]);
        }

        return true;
    }

    /**
     * The submitted terms to drop for a refusal, each with the reasons it is dropped for.
     *
     * A reason keyed by a term the fields carried drops that term. A reason keyed by a term they
     * did not carry — an effective date the fields give that falls after an end recorded earlier
     * is reported against the end — drops the first of the terms the refusal names as its causes
     * that the fields did carry: the effective date there, auto-renew for a renewal term or an end
     * auto-renew needs. Nothing else is dropped. Should a reason name no cause among the submitted
     * terms (none of the checks today does), everything is dropped, so the caller still ends.
     *
     * @param  list<string>  $submitted
     * @return array<string, list<string>>
     */
    private static function culprits(InvalidContractTerms $refused, array $submitted): array
    {
        $culprits = [];

        foreach ($refused->errors as $key => $reasons) {
            $term = in_array($key, $submitted, true)
                ? $key
                : (array_values(array_intersect($refused->causes[$key] ?? [], $submitted))[0] ?? null);

            if ($term === null) {
                return array_fill_keys($submitted, array_merge(...array_values($refused->errors)));
            }

            $culprits[$term] = [...($culprits[$term] ?? []), ...$reasons];
        }

        return $culprits;
    }

    private function create(
        Envelope $envelope,
        AuditActor $actor,
        InstrumentKind $kind = InstrumentKind::Original,
        bool $restates = false,
        ?TermDate $effective = null,
        ?string $note = null,
    ): ContractInstrument {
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
            'kind' => $kind,
            'restates' => $restates,
            'source' => InstrumentSource::Envelope,
            'envelope_id' => $envelope->getKey(),
            'executed_at' => $envelope->completed_at,
            'effective_at' => $effective?->midnight(),
            'attached_by_type' => $actor->type,
            'attached_by_id' => $actor->id,
            'attached_by_label' => $actor->label,
            'attached_at' => CarbonImmutable::now(),
            'note' => $note,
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
            'envelope_title' => $envelope->title,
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

<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use App\Domain\Contracts\Enums\TermField;
use App\Domain\Contracts\History\HistoryFlags;
use App\Domain\Contracts\Lifecycle\ContractChangeRefused;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractTerm;
use App\Domain\Contracts\Status\ContractStatusRefresher;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Records terms on an instrument. The one way terms get written.
 *
 * Every surface that sets terms calls this: the contract page's form and
 * `POST /api/v1/contracts/{contract}/instruments/{instrument}/terms` today, and — the seam they are
 * built for — import, which carries terms in its payload, and recording an amendment, renewal,
 * termination or non-renewal notice, which creates the instrument and then sets its terms here.
 *
 * - **Append-only.** Each field changed becomes a new `contract_terms` row credited to the
 *   instrument, with who set it, when, and the reason given. Nothing is updated in place; a
 *   correction is another row, and the history keeps both.
 * - **Only what changes.** A field whose latest value on this instrument is already the one given
 *   is left out; a call that changes nothing writes nothing and audits nothing.
 * - **Validated as a whole.** The values are checked one by one ({@see TermField::normalise()}),
 *   and then the contract's effective terms *as they would be* are checked together: the term
 *   cannot end before it starts, a termination cannot take effect before the contract does, and
 *   auto-renew needs a renewal term. Every problem is reported at once, keyed by field, and
 *   nothing is written.
 * - **Audited and applied at once.** One `contracts.terms_set` audit event per change, then the
 *   history flags are re-evaluated ({@see HistoryFlags}) and the status is recomputed by
 *   {@see ContractStatusRefresher} inside the same transaction — the same code path as the daily
 *   job, so the status read back after saving is the one the change caused.
 *
 * Authorization is the caller's: this service trusts that whoever it is told is acting may.
 */
final readonly class TermsRecorder
{
    public const TERMS_SET = 'contracts.terms_set';

    public const MAX_NOTE_LENGTH = 1000;

    public function __construct(
        private ConnectionInterface $db,
        private ContractClock $clock,
        private ContractStatusRefresher $refresher,
        private HistoryFlags $flags,
        private AuditRecorder $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $changes  Keyed by {@see TermField} value; null is a value.
     * @param  array<string, string>  $fromFields  For values read from a signed envelope's fields
     *                                             (issue #230): the field each came from, keyed by
     *                                             {@see TermField} value. Those entries are stored
     *                                             with source {@see ContractTerm::SOURCE_FIELD_VALUE}.
     * @param  bool  $refresh  False for a caller that records more in the same transaction and then
     *                         applies the flags and refreshes the status itself, once (the recorder
     *                         attaching a signed agreement): a status reached only between two of its
     *                         writes is never stored or published. The outcome is then null.
     *
     * @throws InvalidContractTerms
     * @throws ContractChangeRefused `instrument_moved` when the instrument left the contract it was found in.
     */
    public function set(
        ContractInstrument $instrument,
        array $changes,
        ?string $note,
        AuditActor $actor,
        ?TermDate $today = null,
        array $fromFields = [],
        bool $refresh = true,
    ): TermsChange {
        $normalised = $this->normalise($instrument, $changes);
        $note = self::cleanNote($note);

        return $this->db->transaction(function () use ($instrument, $normalised, $note, $actor, $today, $fromFields, $refresh): TermsChange {
            // The contract first, then the instrument: the order every writer of a contract's
            // instruments takes them in ({@see \App\Domain\Contracts\Lifecycle\InstrumentMover}
            // locks both contracts, then the instrument). A move in progress holds the contract,
            // so this waits for it and then reads where the instrument is now.
            $named = (int) $instrument->contract_id;

            /** @var Contract $contract */
            $contract = Contract::query()->whereKey($named)->lockForUpdate()->firstOrFail();

            /** @var ContractInstrument $instrument */
            $instrument = ContractInstrument::query()->whereKey($instrument->getKey())->lockForUpdate()->firstOrFail();

            // Moved since the caller found it in the contract it named: the request was about
            // that contract's history, so it is refused rather than applied to another one —
            // whose checks, status and flags this transaction has not taken.
            if ((int) $instrument->contract_id !== $named) {
                throw new ContractChangeRefused(
                    ContractChangeRefused::MOVED,
                    'This document was moved to another contract while its terms were being saved. Open that contract and set them there.',
                    ['instrument_id' => $instrument->public_id],
                );
            }

            $instruments = ContractInstrument::query()->where('contract_id', $contract->getKey())->orderBy('sequence')->get();
            $entries = ContractTerm::forContract($contract->getKey())->get();

            $current = [];

            foreach ($entries as $entry) {
                if ((int) $entry->instrument_id === (int) $instrument->getKey()) {
                    $current[$entry->field] = $entry->value;
                }
            }

            $applied = [];

            foreach ($normalised as $field => $value) {
                if (array_key_exists($field, $current) && $current[$field] === $value) {
                    continue;
                }

                $applied[$field] = ['from' => $current[$field] ?? null, 'was_set' => array_key_exists($field, $current), 'to' => $value];
            }

            if ($applied === []) {
                return new TermsChange(null, [], null);
            }

            $this->assertCoherent($instruments, $entries, $instrument, $applied);

            $changeId = (string) Str::ulid();
            $now = CarbonImmutable::now();
            $written = [];

            foreach ($applied as $field => $change) {
                $written[] = ContractTerm::query()->create([
                    'contract_id' => $contract->getKey(),
                    'instrument_id' => $instrument->getKey(),
                    'change_id' => $changeId,
                    'field' => $field,
                    'value' => $change['to'],
                    'note' => $note,
                    'source' => isset($fromFields[$field]) ? ContractTerm::SOURCE_FIELD_VALUE : null,
                    'source_field_id' => $fromFields[$field] ?? null,
                    'set_by_type' => $actor->type,
                    'set_by_id' => $actor->id,
                    'set_by_label' => $actor->label,
                    'set_at' => $now,
                ]);
            }

            $this->audit->record($actor, self::TERMS_SET, $contract, [
                'contract' => $contract->public_id,
                'instrument' => $instrument->public_id,
                'instrument_kind' => $instrument->kind->value,
                'change' => $changeId,
                'changes' => array_map(static fn (array $change): array => [
                    'from' => $change['from'],
                    'was_set' => $change['was_set'],
                    'to' => $change['to'],
                ], $applied),
                'note' => $note,
                ...(array_intersect_key($fromFields, $applied) !== [] ? [
                    'source' => ContractTerm::SOURCE_FIELD_VALUE,
                    'fields' => array_intersect_key($fromFields, $applied),
                ] : []),
            ]);

            if (! $refresh) {
                return new TermsChange($changeId, $written, null);
            }

            // A term can make a history impossible (a termination's date moving before an
            // amendment took effect) or possible again, so the flags follow every change.
            $this->flags->apply($contract, $actor);

            $outcome = $this->refresher->refresh($contract, $today ?? $this->clock->today(), $actor);

            return new TermsChange($changeId, $written, $outcome);
        });
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, string|null>
     *
     * @throws InvalidContractTerms
     */
    private function normalise(ContractInstrument $instrument, array $changes): array
    {
        if ($changes === []) {
            throw InvalidContractTerms::field('terms', 'Name at least one term to set.');
        }

        $errors = [];
        $normalised = [];

        foreach ($changes as $name => $value) {
            $field = TermField::tryFrom((string) $name);

            if ($field === null) {
                $errors[(string) $name][] = 'Unknown term. Use one of '.implode(', ', TermField::values()).'.';

                continue;
            }

            if (! $field->allowedOn($instrument->kind)) {
                $errors[$field->value][] = $field->label().' can only be set on a termination.';

                continue;
            }

            try {
                $normalised[$field->value] = $field->normalise($value);
            } catch (InvalidArgumentException $invalid) {
                $errors[$field->value][] = $invalid->getMessage();
            }
        }

        if ($errors !== []) {
            throw new InvalidContractTerms($errors);
        }

        return $normalised;
    }

    /**
     * Check the effective terms the change would produce.
     *
     * @param  iterable<ContractInstrument>  $instruments
     * @param  iterable<ContractTerm>  $entries
     * @param  array<string, array{from: string|null, was_set: bool, to: string|null}>  $applied
     *
     * @throws InvalidContractTerms
     */
    private function assertCoherent(iterable $instruments, iterable $entries, ContractInstrument $instrument, array $applied): void
    {
        $prospective = [];

        foreach (TermsSnapshot::of($instruments, $entries, $this->clock->timezone())->instruments as $snapshot) {
            if ($snapshot->instrumentId === $instrument->public_id) {
                $terms = $snapshot->terms;

                foreach ($applied as $field => $change) {
                    $terms[$field] = $change['to'];
                }

                $snapshot = new InstrumentTerms(
                    $snapshot->instrumentId,
                    $snapshot->sequence,
                    $snapshot->kind,
                    $snapshot->restates,
                    $terms,
                    $snapshot->effectiveDate,
                );
            }

            $prospective[] = $snapshot;
        }

        $terms = TermsFold::fold($prospective);
        $errors = [];
        $causes = [];
        $effective = $terms->effectiveDate();
        $end = $terms->termEnd();
        $termination = $terms->terminationEffectiveDate();

        if ($effective !== null && $end !== null && $end->isBefore($effective)) {
            $errors[TermField::TermEnd->value][] = sprintf(
                'The term would end (%s) before the contract takes effect (%s).',
                $end->value,
                $effective->value,
            );
            self::cause($causes, TermField::TermEnd, TermField::EffectiveDate);
        }

        if ($effective !== null && $termination !== null && $termination->isBefore($effective)) {
            $errors[TermField::TerminationEffectiveDate->value][] = sprintf(
                'The termination would take effect (%s) before the contract does (%s).',
                $termination->value,
                $effective->value,
            );
            self::cause($causes, TermField::TerminationEffectiveDate, TermField::EffectiveDate);
        }

        if ($terms->autoRenew() && $terms->renewalTermMonths() === null) {
            $errors[TermField::RenewalTermMonths->value][] = 'Auto-renew needs a renewal term: how many months each renewal runs.';
            self::cause($causes, TermField::RenewalTermMonths, TermField::AutoRenew);
        }

        if ($terms->autoRenew() && $end === null) {
            $errors[TermField::TermEnd->value][] = 'Auto-renew needs a term end to renew from.';
            self::cause($causes, TermField::TermEnd, TermField::AutoRenew);
        }

        if ($errors !== []) {
            throw new InvalidContractTerms($errors, $causes);
        }
    }

    /**
     * @param  array<string, list<string>>  $causes
     */
    private static function cause(array &$causes, TermField $key, TermField $other): void
    {
        $causes[$key->value] = array_values(array_unique([...($causes[$key->value] ?? [$key->value]), $other->value]));
    }

    private static function cleanNote(?string $note): ?string
    {
        $note = trim((string) $note);

        if ($note === '') {
            return null;
        }

        return mb_substr($note, 0, self::MAX_NOTE_LENGTH);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Contracts\History;

use App\Domain\Contracts\Enums\ContractFlag;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\TermField;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractTerm;
use App\Domain\Contracts\Terms\ContractClock;
use App\Domain\Contracts\Terms\InstrumentTerms;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Contracts\Terms\TermsSnapshot;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use Carbon\CarbonImmutable;

/**
 * Raises and clears a contract's history flags. Messy histories are flagged, never refused.
 *
 * The flags are derived from the instruments and their terms, like status: {@see reasons()} is
 * pure, and {@see apply()} writes what it finds, keeping the time a flag that is still raised was
 * first raised, and audits any change.
 *
 * - `no_documents` — the contract holds no instrument at all: every one was moved to another
 *   contract. The contract is kept, with its history; attaching anything clears it.
 * - `original_not_on_file` — no instrument is an original. Cleared as soon as one is attached.
 * - `history_needs_review` — an ordering that cannot have happened:
 *   - an amendment, renewal or non-renewal notice that takes effect on or after the day a
 *     termination took effect;
 *   - any later document that takes effect before the original did;
 *   - more than one original.
 *
 * A document's date here is when it took effect: its effective date, or else the day it was
 * executed. A termination's is its `termination_effective_date` term when it carries one.
 */
final readonly class HistoryFlags
{
    public const FLAGS_CHANGED = 'contracts.flags_changed';

    /** Kinds that cannot take effect once the contract has been terminated. */
    private const NOT_AFTER_TERMINATION = [InstrumentKind::Amendment, InstrumentKind::Renewal, InstrumentKind::NonRenewalNotice];

    public function __construct(
        private ContractClock $clock,
        private AuditRecorder $audit,
    ) {}

    /**
     * The flags a history calls for, each with its reason.
     *
     * @param  list<InstrumentTerms>  $instruments  In sequence order.
     * @return array<string, string> Keyed by {@see ContractFlag} value.
     */
    public static function reasons(array $instruments): array
    {
        if ($instruments === []) {
            return [
                ContractFlag::NoDocuments->value => 'No document is on file: every document this contract held was moved to '
                    .'another contract. The contract and its history are kept.',
            ];
        }

        $flags = [];
        $originals = array_values(array_filter($instruments, static fn (InstrumentTerms $instrument): bool => $instrument->kind === InstrumentKind::Original));

        if ($originals === []) {
            $first = $instruments[0];
            $flags[ContractFlag::OriginalNotOnFile->value] = sprintf(
                'No original is on file. The earliest document is the %s%s.',
                self::name($first),
                $first->effectiveDate === null ? '' : ', effective '.$first->effectiveDate->value,
            );
        }

        $review = [];

        if (count($originals) > 1) {
            $review[] = sprintf(
                'More than one original is on file (%s).',
                implode(', ', array_map(static fn (InstrumentTerms $original): string => '#'.$original->sequence, $originals)),
            );
        }

        $original = $originals[0] ?? null;

        if ($original !== null && $original->effectiveDate !== null) {
            foreach ($instruments as $instrument) {
                if ($instrument->kind !== InstrumentKind::Original
                    && $instrument->effectiveDate !== null
                    && $instrument->effectiveDate->isBefore($original->effectiveDate)) {
                    $review[] = sprintf(
                        'The %s takes effect on %s, before the original (#%d) did on %s.',
                        self::name($instrument),
                        $instrument->effectiveDate->value,
                        $original->sequence,
                        $original->effectiveDate->value,
                    );
                }
            }
        }

        foreach ($instruments as $termination) {
            $terminatedOn = self::terminationDate($termination);

            if ($terminatedOn === null) {
                continue;
            }

            foreach ($instruments as $instrument) {
                if (in_array($instrument->kind, self::NOT_AFTER_TERMINATION, true)
                    && $instrument->effectiveDate !== null
                    && ! $instrument->effectiveDate->isBefore($terminatedOn)) {
                    $review[] = sprintf(
                        'The %s takes effect on %s, after the termination (#%d) took effect on %s.',
                        self::name($instrument),
                        $instrument->effectiveDate->value,
                        $termination->sequence,
                        $terminatedOn->value,
                    );
                }
            }
        }

        if ($review !== []) {
            $flags[ContractFlag::HistoryNeedsReview->value] = implode(' ', array_values(array_unique($review)));
        }

        return $flags;
    }

    /**
     * Work out the contract's flags from what is recorded now and write them. Call inside the
     * transaction that changed the history or the terms, holding the contract's row lock. Every
     * writer calls it — import, the recorder, a recorded notice, a move and
     * {@see TermsRecorder} — so this is the one computation of the flags.
     */
    public function apply(Contract $contract, AuditActor $actor): void
    {
        $snapshot = TermsSnapshot::of(
            ContractInstrument::query()->where('contract_id', $contract->getKey())->orderBy('sequence')->get(),
            ContractTerm::forContract($contract->getKey())->get(),
            $this->clock->timezone(),
        );

        $before = $contract->raisedFlags();
        $now = CarbonImmutable::now()->toIso8601String();
        $after = [];

        foreach (self::reasons($snapshot->instruments) as $flag => $reason) {
            $after[$flag] = [
                'reason' => $reason,
                'raised_at' => $before[$flag]['raised_at'] ?? $now,
            ];
        }

        ksort($after);

        if (self::sameFlags($before, $after)) {
            return;
        }

        $contract->flags = $after === [] ? null : $after;
        $contract->save();

        $this->audit->record($actor, self::FLAGS_CHANGED, $contract, [
            'contract' => $contract->public_id,
            'raised' => array_values(array_diff(array_keys($after), array_keys($before))),
            'cleared' => array_values(array_diff(array_keys($before), array_keys($after))),
            'flags' => array_map(static fn (array $flag): ?string => $flag['reason'], $after),
        ]);
    }

    private static function terminationDate(InstrumentTerms $instrument): ?TermDate
    {
        if ($instrument->kind !== InstrumentKind::Termination) {
            return null;
        }

        $stated = $instrument->terms[TermField::TerminationEffectiveDate->value] ?? null;

        return ($stated === null ? null : TermDate::tryParse($stated)) ?? $instrument->effectiveDate;
    }

    private static function name(InstrumentTerms $instrument): string
    {
        return sprintf('%s (#%d)', mb_strtolower($instrument->kind->label()), $instrument->sequence);
    }

    /**
     * @param  array<string, array{reason: string|null, raised_at: string|null}>  $before
     * @param  array<string, array{reason: string, raised_at: string|null}>  $after
     */
    private static function sameFlags(array $before, array $after): bool
    {
        if (count($before) !== count($after)) {
            return false;
        }

        foreach ($after as $flag => $detail) {
            if (! isset($before[$flag]) || ($before[$flag]['reason'] ?? null) !== $detail['reason']) {
                return false;
            }
        }

        return true;
    }
}

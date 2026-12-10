<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use App\Domain\Contracts\Enums\ContractStatus;

/**
 * What {@see StatusCalculator} derived for one contract on one day.
 *
 * - `currentTermEnd` — the last day of the term in force, after any automatic renewals; null
 *   for a contract with no fixed end.
 * - `previousTermEnd` — the term end the current term renewed from, when `renewals` > 0.
 * - `renewals` — how many times the recorded term end has rolled over to reach the current one.
 * - `willRenew` — the current term renews by itself at its end.
 * - `noticeDeadline` — the last day to give notice of non-renewal for the current term: only for
 *   a term that will renew, has a notice period, and no recorded termination.
 * - `terminatesOn` — the effective date of a recorded termination, past or future.
 * - `endsOn` — the day the contract will stop, if nothing else is recorded: the term end of a
 *   term that will not renew, or the termination date, whichever comes first. Null while it
 *   runs open-ended.
 * - `endedOn` — set once it has stopped (`expired` or `terminated`): the term end, or the
 *   termination's effective date.
 * - `expiringReason` — for `expiring`: `term_end`, `termination`, or `notice_deadline`.
 * - `determined` — false when the contract has no terms at all; it is then `active` and nothing
 *   else is derived.
 */
final readonly class DerivedStatus
{
    public const REASON_TERM_END = 'term_end';

    public const REASON_TERMINATION = 'termination';

    public const REASON_NOTICE_DEADLINE = 'notice_deadline';

    public function __construct(
        public ContractStatus $status,
        public bool $determined = false,
        public ?TermDate $effectiveDate = null,
        public ?TermDate $currentTermEnd = null,
        public ?TermDate $previousTermEnd = null,
        public int $renewals = 0,
        public bool $willRenew = false,
        public ?TermDate $noticeDeadline = null,
        public ?TermDate $terminatesOn = null,
        public ?TermDate $endsOn = null,
        public ?TermDate $endedOn = null,
        public ?string $expiringReason = null,
    ) {}

    public static function undetermined(): self
    {
        return new self(ContractStatus::Active);
    }

    /**
     * A contract that holds no document: every one was moved to another contract. It has no terms
     * (they belong to the documents), so nothing else is derived, and it has not ended.
     */
    public static function noDocuments(): self
    {
        return new self(ContractStatus::NoDocuments);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'effective_date' => $this->effectiveDate?->value,
            'current_term_end' => $this->currentTermEnd?->value,
            'previous_term_end' => $this->previousTermEnd?->value,
            'renewals' => $this->renewals,
            'will_renew' => $this->willRenew,
            'notice_deadline' => $this->noticeDeadline?->value,
            'terminates_on' => $this->terminatesOn?->value,
            'ends_on' => $this->endsOn?->value,
            'ended_on' => $this->endedOn?->value,
            'expiring_reason' => $this->expiringReason,
        ];
    }
}

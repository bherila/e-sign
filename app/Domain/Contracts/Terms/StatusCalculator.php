<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use App\Domain\Contracts\Enums\ContractStatus;

/**
 * A contract's status on a given day, from its effective terms and its non-renewal notices.
 *
 * Pure: the caller supplies "today" (a calendar date in `esign.contracts.timezone`) and the lead
 * time, so the rules below are pinned by unit tests (tests/Unit/Contracts/StatusCalculatorTest.php)
 * rather than by the clock. docs/contracts/README.md walks through an example.
 *
 * ## The rules, in the order they are applied
 *
 * 0. **No terms** — every field unset or null: `active`, and nothing else is derived. A
 *    contract signed here starts like this until someone records its terms.
 * 1. **Roll the term forward.** With `auto_renew`, a `renewal_term_months` and a `term_end`, a
 *    term that has passed renews: each renewal runs from the day after the previous end for the
 *    renewal term, so the k-th end is `(term_end + 1 day) + k × months − 1 day` (computed from
 *    the recorded end each time, so short months never drift it). It keeps rolling until the
 *    current end is today or later — **unless** a `non_renewal_notice` blocks it: a notice
 *    targets the first term end on or after its effective date, and the term it targets does not
 *    renew. `auto_renew` without a renewal term does not roll; the write path refuses that
 *    combination, so it can only come from data written some other way.
 * 2. **Ended?** The contract stops on the earlier of: the day after the last term end that will
 *    not renew, and a termination's effective date. Once that day has arrived it is `expired`
 *    (ended on the term end) or `terminated` (ended on the termination date). A termination on
 *    the same day the term would lapse counts as a termination.
 * 3. **Pending** — before the effective date.
 * 4. **Expiring** — within the lead time of the end it is heading for (a term end that will not
 *    renew, or a future termination: `terminates_on` is exposed while it reads `active` or
 *    `expiring`), or, for a term that will renew, from lead-time days before its notice
 *    deadline through the deadline itself. Once that deadline passes without a notice, the
 *    renewal is committed and it reads `active` again until the next term's window.
 * 5. Otherwise **active**. An evergreen contract (no term end) with no termination stays active
 *    for ever.
 *
 * `superseded` is never derived; see {@see ContractStatus::Superseded}.
 */
final class StatusCalculator
{
    /** A guard on the roll-forward: 2,400 renewals of one month is two centuries. */
    private const MAX_RENEWALS = 2400;

    /**
     * @param  iterable<TermDate>  $nonRenewalNotices  The effective date of every non-renewal notice.
     */
    public static function calculate(EffectiveTerms $terms, iterable $nonRenewalNotices, TermDate $today, int $leadDays): DerivedStatus
    {
        if ($terms->isEmpty()) {
            return DerivedStatus::undetermined();
        }

        $leadDays = max(0, $leadDays);
        $notices = [];

        foreach ($nonRenewalNotices as $notice) {
            $notices[] = $notice;
        }

        $effectiveDate = $terms->effectiveDate();
        $termEnd = $terms->termEnd();
        $terminatesOn = $terms->terminationEffectiveDate();
        $months = $terms->renewalTermMonths();
        $renews = $terms->autoRenew() && $months !== null && $months > 0 && $termEnd !== null;

        // 1. Roll the term forward.
        $currentEnd = $termEnd;
        $previousEnd = null;
        $renewals = 0;
        $willRenew = false;

        if ($termEnd !== null) {
            $anchor = $termEnd->addDays(1);

            for ($k = 0; ; $k++) {
                $end = $k === 0 ? $termEnd : $anchor->addMonths($k * (int) $months)->subDays(1);
                $previous = $k === 0 ? null : $currentEnd;
                $currentEnd = $end;
                $renewals = $k;
                $previousEnd = $previous;

                if (! $renews || self::blocked($notices, $end, $previous)) {
                    $willRenew = false;

                    break;
                }

                if (! $end->isBefore($today) || $k >= self::MAX_RENEWALS) {
                    $willRenew = true;

                    break;
                }
            }
        }

        $noticeDays = $terms->noticePeriodDays();
        $noticeDeadline = $willRenew && $noticeDays !== null && $terminatesOn === null && $currentEnd !== null
            ? $currentEnd->subDays($noticeDays)
            : null;

        // 2. Where it is heading: the earlier of a lapse and a termination.
        $lapseDay = ! $willRenew && $currentEnd !== null ? $currentEnd->addDays(1) : null;
        $endsByTermination = $terminatesOn !== null && ($lapseDay === null || ! $terminatesOn->isAfter($lapseDay));
        $endsOn = match (true) {
            $endsByTermination => $terminatesOn,
            $lapseDay !== null => $currentEnd,
            default => null,
        };
        $stopDay = $endsByTermination ? $terminatesOn : $lapseDay;

        $derived = static fn (ContractStatus $status, ?TermDate $endedOn = null, ?string $reason = null): DerivedStatus => new DerivedStatus(
            status: $status,
            determined: true,
            effectiveDate: $effectiveDate,
            currentTermEnd: $currentEnd,
            previousTermEnd: $previousEnd,
            renewals: $renewals,
            willRenew: $willRenew,
            noticeDeadline: $noticeDeadline,
            terminatesOn: $terminatesOn,
            endsOn: $endsOn,
            endedOn: $endedOn,
            expiringReason: $reason,
        );

        if ($stopDay !== null && ! $today->isBefore($stopDay)) {
            return $endsByTermination
                ? $derived(ContractStatus::Terminated, $terminatesOn)
                : $derived(ContractStatus::Expired, $currentEnd);
        }

        // 3. Not yet in force.
        if ($effectiveDate !== null && $today->isBefore($effectiveDate)) {
            return $derived(ContractStatus::Pending);
        }

        // 4. Something needs doing soon.
        if ($endsOn !== null && ! $today->isBefore($endsOn->subDays($leadDays))) {
            return $derived(
                ContractStatus::Expiring,
                null,
                $endsByTermination ? DerivedStatus::REASON_TERMINATION : DerivedStatus::REASON_TERM_END,
            );
        }

        if ($noticeDeadline !== null
            && ! $today->isBefore($noticeDeadline->subDays($leadDays))
            && ! $today->isAfter($noticeDeadline)) {
            return $derived(ContractStatus::Expiring, null, DerivedStatus::REASON_NOTICE_DEADLINE);
        }

        return $derived(ContractStatus::Active);
    }

    /**
     * Whether a non-renewal notice targets this term end: one effective on or before it and after
     * the previous term end (for the first term, any notice on or before it).
     *
     * @param  list<TermDate>  $notices
     */
    private static function blocked(array $notices, TermDate $end, ?TermDate $previousEnd): bool
    {
        foreach ($notices as $notice) {
            if (! $notice->isAfter($end) && ($previousEnd === null || $notice->isAfter($previousEnd))) {
                return true;
            }
        }

        return false;
    }
}

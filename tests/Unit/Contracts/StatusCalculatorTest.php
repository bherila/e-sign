<?php

declare(strict_types=1);

namespace Tests\Unit\Contracts;

use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Terms\DerivedStatus;
use App\Domain\Contracts\Terms\InstrumentTerms;
use App\Domain\Contracts\Terms\StatusCalculator;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Contracts\Terms\TermsFold;
use PHPUnit\Framework\TestCase;

/**
 * Status from terms, notices and a given day. Lead time is 30 days throughout.
 */
final class StatusCalculatorTest extends TestCase
{
    private const LEAD = 30;

    public function test_a_contract_with_no_terms_is_active_and_nothing_is_derived(): void
    {
        $derived = $this->on('2027-06-01', []);

        $this->assertSame(ContractStatus::Active, $derived->status);
        $this->assertFalse($derived->determined);
        $this->assertNull($derived->currentTermEnd);
        $this->assertNull($derived->endedOn);
    }

    public function test_pending_before_the_effective_date_then_active(): void
    {
        $terms = ['effective_date' => '2027-01-01', 'term_end' => '2027-12-31'];

        $this->assertSame(ContractStatus::Pending, $this->on('2026-12-31', $terms)->status);
        $this->assertSame(ContractStatus::Active, $this->on('2027-01-01', $terms)->status);
        $this->assertSame('2027-12-31', $this->on('2027-01-01', $terms)->endsOn?->value);
    }

    public function test_a_fixed_term_is_expiring_inside_the_lead_time_and_expired_the_day_after_it_ends(): void
    {
        $terms = ['effective_date' => '2027-01-01', 'term_end' => '2027-12-31'];

        $this->assertSame(ContractStatus::Active, $this->on('2027-11-30', $terms)->status);

        $expiring = $this->on('2027-12-01', $terms);
        $this->assertSame(ContractStatus::Expiring, $expiring->status);
        $this->assertSame(DerivedStatus::REASON_TERM_END, $expiring->expiringReason);

        $this->assertSame(ContractStatus::Expiring, $this->on('2027-12-31', $terms)->status);

        $expired = $this->on('2028-01-01', $terms);
        $this->assertSame(ContractStatus::Expired, $expired->status);
        $this->assertSame('2027-12-31', $expired->endedOn?->value);
    }

    public function test_an_evergreen_contract_stays_active(): void
    {
        $terms = ['effective_date' => '2020-01-01', 'term_end' => null, 'notice_period_days' => '90'];

        $derived = $this->on('2099-06-01', $terms);

        $this->assertSame(ContractStatus::Active, $derived->status);
        $this->assertNull($derived->endsOn);
        $this->assertNull($derived->noticeDeadline);
    }

    public function test_auto_renew_rolls_the_term_forward_until_it_is_current(): void
    {
        $terms = ['effective_date' => '2025-01-01', 'term_end' => '2025-12-31', 'auto_renew' => '1', 'renewal_term_months' => '12'];

        $derived = $this->on('2027-03-15', $terms);

        $this->assertSame(ContractStatus::Active, $derived->status);
        $this->assertSame('2027-12-31', $derived->currentTermEnd?->value);
        $this->assertSame('2026-12-31', $derived->previousTermEnd?->value);
        $this->assertSame(2, $derived->renewals);
        $this->assertTrue($derived->willRenew);
        $this->assertNull($derived->endsOn);

        // The last day of a term is still that term.
        $this->assertSame('2025-12-31', $this->on('2025-12-31', $terms)->currentTermEnd?->value);
        $this->assertSame('2026-12-31', $this->on('2026-01-01', $terms)->currentTermEnd?->value);
    }

    public function test_monthly_renewals_follow_the_calendar_without_drifting(): void
    {
        $terms = ['term_end' => '2027-01-31', 'auto_renew' => '1', 'renewal_term_months' => '1'];

        $this->assertSame('2027-02-28', $this->on('2027-02-10', $terms)->currentTermEnd?->value);
        $this->assertSame('2027-03-31', $this->on('2027-03-01', $terms)->currentTermEnd?->value);
    }

    public function test_a_renewing_term_is_expiring_up_to_its_notice_deadline_and_active_after_it(): void
    {
        $terms = ['term_end' => '2027-12-31', 'auto_renew' => '1', 'renewal_term_months' => '12', 'notice_period_days' => '60'];

        // Deadline: 2027-12-31 minus 60 days = 2027-11-01; the window opens 30 days before.
        $this->assertSame('2027-11-01', $this->on('2027-06-01', $terms)->noticeDeadline?->value);
        $this->assertSame(ContractStatus::Active, $this->on('2027-10-01', $terms)->status);

        $inWindow = $this->on('2027-10-02', $terms);
        $this->assertSame(ContractStatus::Expiring, $inWindow->status);
        $this->assertSame(DerivedStatus::REASON_NOTICE_DEADLINE, $inWindow->expiringReason);
        $this->assertSame(ContractStatus::Expiring, $this->on('2027-11-01', $terms)->status);

        // Deadline passed without notice: the renewal is committed.
        $this->assertSame(ContractStatus::Active, $this->on('2027-11-02', $terms)->status);

        // And next year's window.
        $next = $this->on('2028-10-15', $terms);
        $this->assertSame(ContractStatus::Expiring, $next->status);
        $this->assertSame('2028-12-31', $next->currentTermEnd?->value);
        $this->assertSame('2028-11-01', $next->noticeDeadline?->value);
    }

    public function test_a_non_renewal_notice_stops_the_renewal_of_the_term_it_targets(): void
    {
        $terms = ['term_end' => '2026-12-31', 'auto_renew' => '1', 'renewal_term_months' => '12', 'notice_period_days' => '60'];
        $notices = ['2026-10-01'];

        $before = $this->on('2026-12-10', $terms, $notices);
        $this->assertFalse($before->willRenew);
        $this->assertNull($before->noticeDeadline);
        $this->assertSame('2026-12-31', $before->endsOn?->value);
        $this->assertSame(ContractStatus::Expiring, $before->status);
        $this->assertSame(DerivedStatus::REASON_TERM_END, $before->expiringReason);

        $after = $this->on('2027-01-01', $terms, $notices);
        $this->assertSame(ContractStatus::Expired, $after->status);
        $this->assertSame('2026-12-31', $after->endedOn?->value);
        $this->assertSame(0, $after->renewals);
    }

    public function test_a_notice_after_a_term_end_targets_the_next_one(): void
    {
        $terms = ['term_end' => '2026-12-31', 'auto_renew' => '1', 'renewal_term_months' => '12'];
        $notices = ['2027-03-01'];

        $renewed = $this->on('2027-02-01', $terms, $notices);
        $this->assertSame('2027-12-31', $renewed->currentTermEnd?->value);
        $this->assertFalse($renewed->willRenew);
        $this->assertSame(1, $renewed->renewals);

        $expired = $this->on('2028-01-01', $terms, $notices);
        $this->assertSame(ContractStatus::Expired, $expired->status);
        $this->assertSame('2027-12-31', $expired->endedOn?->value);
    }

    public function test_a_notice_on_the_term_end_itself_still_counts(): void
    {
        $terms = ['term_end' => '2026-12-31', 'auto_renew' => '1', 'renewal_term_months' => '12'];

        $this->assertSame(ContractStatus::Expired, $this->on('2027-01-01', $terms, ['2026-12-31'])->status);
    }

    public function test_a_future_termination_reads_active_then_expiring_then_terminated(): void
    {
        $terms = [
            'term_end' => '2028-12-31',
            'auto_renew' => '1',
            'renewal_term_months' => '12',
            'notice_period_days' => '30',
            'termination_effective_date' => '2027-06-01',
        ];

        $active = $this->on('2027-01-15', $terms);
        $this->assertSame(ContractStatus::Active, $active->status);
        $this->assertSame('2027-06-01', $active->terminatesOn?->value);
        $this->assertSame('2027-06-01', $active->endsOn?->value);
        $this->assertNull($active->noticeDeadline, 'A recorded termination makes the notice deadline moot.');

        $expiring = $this->on('2027-05-02', $terms);
        $this->assertSame(ContractStatus::Expiring, $expiring->status);
        $this->assertSame(DerivedStatus::REASON_TERMINATION, $expiring->expiringReason);

        $this->assertSame(ContractStatus::Expiring, $this->on('2027-05-31', $terms)->status);

        $terminated = $this->on('2027-06-01', $terms);
        $this->assertSame(ContractStatus::Terminated, $terminated->status);
        $this->assertSame('2027-06-01', $terminated->endedOn?->value);
    }

    public function test_whichever_end_comes_first_wins(): void
    {
        // The term lapses before the termination would take effect.
        $lapses = $this->on('2027-02-01', ['term_end' => '2026-12-31', 'termination_effective_date' => '2027-06-01']);
        $this->assertSame(ContractStatus::Expired, $lapses->status);
        $this->assertSame('2026-12-31', $lapses->endedOn?->value);

        // A termination on the day after the last day of the term is a termination.
        $same = $this->on('2027-01-01', ['term_end' => '2026-12-31', 'termination_effective_date' => '2027-01-01']);
        $this->assertSame(ContractStatus::Terminated, $same->status);
    }

    public function test_auto_renew_without_a_renewal_term_does_not_roll(): void
    {
        $derived = $this->on('2027-02-01', ['term_end' => '2026-12-31', 'auto_renew' => '1']);

        $this->assertSame(ContractStatus::Expired, $derived->status);
        $this->assertFalse($derived->willRenew);
    }

    public function test_a_contract_already_ended_before_its_effective_date_reads_ended(): void
    {
        $derived = $this->on('2027-02-01', ['effective_date' => '2027-03-01', 'termination_effective_date' => '2027-01-15']);

        $this->assertSame(ContractStatus::Terminated, $derived->status);
    }

    /** The worked example in docs/contracts/README.md, day by day. */
    public function test_the_worked_example_in_the_readme(): void
    {
        $terms = [
            'effective_date' => '2026-01-01',
            'term_end' => '2026-12-31',
            'auto_renew' => '1',
            'renewal_term_months' => '12',
            'notice_period_days' => '60',
        ];

        $this->assertSame(ContractStatus::Pending, $this->on('2025-12-15', $terms)->status);

        $june = $this->on('2026-06-01', $terms);
        $this->assertSame(ContractStatus::Active, $june->status);
        $this->assertSame('2026-11-01', $june->noticeDeadline?->value);
        $this->assertNull($june->endsOn);

        $this->assertSame(ContractStatus::Active, $this->on('2026-10-01', $terms)->status);
        $window = $this->on('2026-10-02', $terms);
        $this->assertSame(ContractStatus::Expiring, $window->status);
        $this->assertSame(DerivedStatus::REASON_NOTICE_DEADLINE, $window->expiringReason);
        $this->assertSame(ContractStatus::Expiring, $this->on('2026-11-01', $terms)->status);
        $this->assertSame(ContractStatus::Active, $this->on('2026-11-02', $terms)->status);

        $renewed = $this->on('2027-01-01', $terms);
        $this->assertSame(ContractStatus::Active, $renewed->status);
        $this->assertSame('2027-12-31', $renewed->currentTermEnd?->value);
        $this->assertSame('2026-12-31', $renewed->previousTermEnd?->value);
        $this->assertSame(1, $renewed->renewals);

        // A non-renewal notice effective 2027-09-15 stops the term ending 2027-12-31 renewing.
        $noticed = $this->on('2027-09-15', $terms, ['2027-09-15']);
        $this->assertSame(ContractStatus::Active, $noticed->status);
        $this->assertSame('2027-12-31', $noticed->endsOn?->value);
        $this->assertNull($noticed->noticeDeadline);
        $this->assertSame(ContractStatus::Expiring, $this->on('2027-12-01', $terms, ['2027-09-15'])->status);

        $expired = $this->on('2028-01-01', $terms, ['2027-09-15']);
        $this->assertSame(ContractStatus::Expired, $expired->status);
        $this->assertSame('2027-12-31', $expired->endedOn?->value);

        // Instead, a termination effective 2027-06-30.
        $terminating = $terms + ['termination_effective_date' => '2027-06-30'];
        $this->assertSame(ContractStatus::Active, $this->on('2027-05-30', $terminating)->status);
        $soon = $this->on('2027-05-31', $terminating);
        $this->assertSame(ContractStatus::Expiring, $soon->status);
        $this->assertSame('2027-06-30', $soon->terminatesOn?->value);
        $this->assertSame(ContractStatus::Terminated, $this->on('2027-06-30', $terminating)->status);
    }

    /**
     * @param  array<string, string|null>  $terms  On one original, except a termination date, which
     *                                             goes on a termination instrument.
     * @param  list<string>  $notices
     */
    private function on(string $today, array $terms, array $notices = []): DerivedStatus
    {
        $termination = array_intersect_key($terms, ['termination_effective_date' => true]);
        $instruments = [new InstrumentTerms('ORIGINAL', 1, InstrumentKind::Original, false, array_diff_key($terms, $termination))];

        if ($termination !== []) {
            $instruments[] = new InstrumentTerms('TERMINATION', 2, InstrumentKind::Termination, false, $termination);
        }

        return StatusCalculator::calculate(
            TermsFold::fold($instruments),
            array_map(static fn (string $date): TermDate => TermDate::parse($date), $notices),
            TermDate::parse($today),
            self::LEAD,
        );
    }
}

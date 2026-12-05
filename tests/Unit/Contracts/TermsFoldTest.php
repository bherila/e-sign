<?php

declare(strict_types=1);

namespace Tests\Unit\Contracts;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\TermField;
use App\Domain\Contracts\Terms\InstrumentTerms;
use App\Domain\Contracts\Terms\TermsFold;
use PHPUnit\Framework\TestCase;

/**
 * Effective terms are the instruments folded in history order, field by field, with a restating
 * amendment wiping the slate first.
 */
final class TermsFoldTest extends TestCase
{
    public function test_no_instruments_and_no_terms_fold_to_nothing(): void
    {
        $this->assertTrue(TermsFold::fold([])->isEmpty());
        $this->assertTrue(TermsFold::fold([$this->instrument('A', 1)])->isEmpty());
    }

    public function test_a_later_instrument_overrides_earlier_ones_field_by_field(): void
    {
        $terms = TermsFold::fold([
            $this->instrument('ORIGINAL', 1, terms: [
                'effective_date' => '2026-01-01',
                'term_end' => '2026-12-31',
                'notice_period_days' => '60',
            ]),
            $this->instrument('AMENDMENT', 2, InstrumentKind::Amendment, terms: ['term_end' => '2027-12-31']),
        ]);

        $this->assertSame('2026-01-01', $terms->effectiveDate()?->value);
        $this->assertSame('2027-12-31', $terms->termEnd()?->value);
        $this->assertSame(60, $terms->noticePeriodDays());
        $this->assertSame('ORIGINAL', $terms->sourceOf(TermField::EffectiveDate));
        $this->assertSame('AMENDMENT', $terms->sourceOf(TermField::TermEnd));
        $this->assertSame('ORIGINAL', $terms->sourceOf(TermField::NoticePeriodDays));
    }

    public function test_history_order_is_the_sequence_not_the_order_given(): void
    {
        $terms = TermsFold::fold([
            $this->instrument('AMENDMENT', 2, InstrumentKind::Amendment, terms: ['term_end' => '2027-12-31']),
            $this->instrument('ORIGINAL', 1, terms: ['term_end' => '2026-12-31']),
        ]);

        $this->assertSame('2027-12-31', $terms->termEnd()?->value);
    }

    public function test_an_explicit_null_overrides_and_an_unset_field_does_not(): void
    {
        $terms = TermsFold::fold([
            $this->instrument('ORIGINAL', 1, terms: ['term_end' => '2026-12-31', 'notice_period_days' => '30']),
            // No fixed end from now on; the notice period is not mentioned, so it stands.
            $this->instrument('AMENDMENT', 2, InstrumentKind::Amendment, terms: ['term_end' => null]),
        ]);

        $this->assertNull($terms->termEnd());
        $this->assertTrue($terms->has(TermField::TermEnd));
        $this->assertSame('AMENDMENT', $terms->sourceOf(TermField::TermEnd));
        $this->assertSame(30, $terms->noticePeriodDays());
    }

    public function test_a_restating_amendment_discards_every_earlier_term(): void
    {
        $terms = TermsFold::fold([
            $this->instrument('ORIGINAL', 1, terms: [
                'effective_date' => '2026-01-01',
                'term_end' => '2026-12-31',
                'auto_renew' => '1',
                'renewal_term_months' => '12',
                'notice_period_days' => '60',
            ]),
            $this->instrument('RESTATEMENT', 2, InstrumentKind::Amendment, restates: true, terms: [
                'effective_date' => '2026-06-01',
                'term_end' => '2028-05-31',
            ]),
            $this->instrument('LATER', 3, InstrumentKind::Amendment, terms: ['notice_period_days' => '90']),
        ]);

        $this->assertSame('2026-06-01', $terms->effectiveDate()?->value);
        $this->assertSame('2028-05-31', $terms->termEnd()?->value);
        $this->assertFalse($terms->autoRenew());
        $this->assertFalse($terms->has(TermField::AutoRenew));
        $this->assertNull($terms->renewalTermMonths());
        $this->assertSame(90, $terms->noticePeriodDays());
        $this->assertSame('RESTATEMENT', $terms->sourceOf(TermField::EffectiveDate));
        $this->assertNull($terms->sourceOf(TermField::AutoRenew));
    }

    public function test_a_termination_date_counts_only_from_a_termination(): void
    {
        $terms = TermsFold::fold([
            $this->instrument('ORIGINAL', 1, terms: ['term_end' => '2027-12-31', 'termination_effective_date' => '2026-03-01']),
        ]);
        $this->assertNull($terms->terminationEffectiveDate());

        $terms = TermsFold::fold([
            $this->instrument('ORIGINAL', 1, terms: ['term_end' => '2027-12-31']),
            $this->instrument('TERMINATION', 2, InstrumentKind::Termination, terms: ['termination_effective_date' => '2027-03-01']),
        ]);
        $this->assertSame('2027-03-01', $terms->terminationEffectiveDate()?->value);
        $this->assertSame('TERMINATION', $terms->sourceOf(TermField::TerminationEffectiveDate));
    }

    public function test_the_presented_terms_carry_typed_values_and_their_instrument(): void
    {
        $terms = TermsFold::fold([
            $this->instrument('ORIGINAL', 1, terms: ['auto_renew' => '1', 'renewal_term_months' => '12', 'term_end' => '2026-12-31']),
        ]);

        $array = $terms->toArray();
        $this->assertSame(['value' => true, 'instrument_id' => 'ORIGINAL'], $array['auto_renew']);
        $this->assertSame(['value' => 12, 'instrument_id' => 'ORIGINAL'], $array['renewal_term_months']);
        $this->assertSame(['value' => '2026-12-31', 'instrument_id' => 'ORIGINAL'], $array['term_end']);
        $this->assertSame(['value' => null, 'instrument_id' => null], $array['notice_period_days']);
    }

    /**
     * @param  array<string, string|null>  $terms
     */
    private function instrument(
        string $id,
        int $sequence,
        InstrumentKind $kind = InstrumentKind::Original,
        bool $restates = false,
        array $terms = [],
    ): InstrumentTerms {
        return new InstrumentTerms($id, $sequence, $kind, $restates, $terms);
    }
}

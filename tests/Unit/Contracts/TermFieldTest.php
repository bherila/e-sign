<?php

declare(strict_types=1);

namespace Tests\Unit\Contracts;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\TermField;
use App\Domain\Contracts\Terms\TermDate;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Term values are written down one canonical way, and anything else is refused with a sentence.
 */
final class TermFieldTest extends TestCase
{
    /**
     * @return iterable<string, array{TermField, mixed, string|null}>
     */
    public static function accepted(): iterable
    {
        yield 'a date' => [TermField::TermEnd, '2027-02-28', '2027-02-28'];
        yield 'a leap day' => [TermField::EffectiveDate, '2028-02-29', '2028-02-29'];
        yield 'no fixed end' => [TermField::TermEnd, null, null];
        yield 'true' => [TermField::AutoRenew, true, '1'];
        yield '"false"' => [TermField::AutoRenew, 'false', '0'];
        yield '0' => [TermField::AutoRenew, 0, '0'];
        yield 'twelve months' => [TermField::RenewalTermMonths, 12, '12'];
        yield 'months as digits' => [TermField::RenewalTermMonths, '24', '24'];
        yield 'no notice' => [TermField::NoticePeriodDays, 0, '0'];
    }

    #[DataProvider('accepted')]
    public function test_a_value_is_normalised(TermField $field, mixed $value, ?string $expected): void
    {
        $this->assertSame($expected, $field->normalise($value));
    }

    /**
     * @return iterable<string, array{TermField, mixed}>
     */
    public static function refused(): iterable
    {
        yield 'a timestamp' => [TermField::TermEnd, '2027-02-28T00:00:00Z'];
        yield 'an impossible date' => [TermField::TermEnd, '2027-02-30'];
        yield 'a short year' => [TermField::EffectiveDate, '27-02-01'];
        yield 'a date with a trailing newline' => [TermField::EffectiveDate, "2027-02-01\n"];
        yield 'a count with a trailing newline' => [TermField::NoticePeriodDays, "30\n"];
        yield 'yes' => [TermField::AutoRenew, 'yes'];
        yield 'zero months' => [TermField::RenewalTermMonths, 0];
        yield 'a fraction' => [TermField::RenewalTermMonths, 1.5];
        yield 'negative notice' => [TermField::NoticePeriodDays, -1];
        yield 'too much notice' => [TermField::NoticePeriodDays, 3651];
    }

    #[DataProvider('refused')]
    public function test_anything_else_is_refused(TermField $field, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        $field->normalise($value);
    }

    public function test_only_a_termination_may_carry_a_termination_date(): void
    {
        $this->assertTrue(TermField::TerminationEffectiveDate->allowedOn(InstrumentKind::Termination));
        $this->assertFalse(TermField::TerminationEffectiveDate->allowedOn(InstrumentKind::Amendment));
        $this->assertTrue(TermField::TermEnd->allowedOn(InstrumentKind::Amendment));
    }

    public function test_month_arithmetic_clamps_to_the_end_of_a_short_month(): void
    {
        $this->assertSame('2027-02-28', TermDate::parse('2027-01-31')->addMonths(1)->value);
        $this->assertSame('2028-02-29', TermDate::parse('2027-02-28')->addDays(1)->addMonths(12)->subDays(1)->value);
    }
}

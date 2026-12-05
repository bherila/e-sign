<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Templates;

use App\Domain\Preparation\Schema\FieldType;

/**
 * What a template field's value means for the agreement's terms (issue #230).
 *
 * A field with a term role is one whose value, once the agreement is signed, is a contract term:
 * the date a party types into an `agreement_date` field marked `term_end` is the day the term
 * ends. The vocabulary is exactly the contract terms (docs/contracts/README.md, "Terms") and
 * nothing more, so a role always has somewhere to go. Preparation owns the words and the rule
 * about which field can carry which; the Contracts module reads the roles from a completed
 * envelope and records the values. Preparation and Signing never learn what a contract is.
 *
 * Which field can carry which role follows from the type of value the role needs:
 *
 * | Role | Value | Field type |
 * |---|---|---|
 * | `effective_date`, `term_end`, `termination_effective_date` | a date | `agreement_date` |
 * | `auto_renew` | true or false | `checkbox` |
 * | `renewal_term_months`, `notice_period_days` | a whole number | `text` |
 *
 * `agreement_date` is the one date field whose value is stored: `signing_date` and
 * `approval_date` are filled from the service's clock at acceptance and are never written as a
 * value. The schema has no number type, so a count goes in a `text` field and is read as a whole
 * number when the agreement is signed; one that does not read as one is skipped then, never
 * refused at signing.
 */
enum TermRole: string
{
    case EffectiveDate = 'effective_date';
    case TermEnd = 'term_end';
    case AutoRenew = 'auto_renew';
    case RenewalTermMonths = 'renewal_term_months';
    case NoticePeriodDays = 'notice_period_days';
    case TerminationEffectiveDate = 'termination_effective_date';

    public function label(): string
    {
        return match ($this) {
            self::EffectiveDate => 'Effective date',
            self::TermEnd => 'Term end',
            self::AutoRenew => 'Auto-renew',
            self::RenewalTermMonths => 'Renewal term (months)',
            self::NoticePeriodDays => 'Notice period (days)',
            self::TerminationEffectiveDate => 'Termination effective date',
        };
    }

    /** `date`, `boolean` or `whole_number`. */
    public function valueKind(): string
    {
        return match ($this) {
            self::EffectiveDate, self::TermEnd, self::TerminationEffectiveDate => 'date',
            self::AutoRenew => 'boolean',
            self::RenewalTermMonths, self::NoticePeriodDays => 'whole_number',
        };
    }

    /**
     * The field types that can carry this role.
     *
     * @return list<FieldType>
     */
    public function fieldTypes(): array
    {
        return match ($this->valueKind()) {
            'date' => [FieldType::AgreementDate],
            'boolean' => [FieldType::Checkbox],
            default => [FieldType::Text],
        };
    }

    public function accepts(FieldType $type): bool
    {
        return in_array($type, $this->fieldTypes(), true);
    }

    /** The sentence that says what kind of field the role needs. */
    public function needs(): string
    {
        return match ($this->valueKind()) {
            'date' => 'a date field (agreement_date)',
            'boolean' => 'a checkbox',
            default => 'a text field holding a whole number',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $role): string => $role->value, self::cases());
    }
}

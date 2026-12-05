<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractTerm;
use App\Domain\Contracts\Status\ContractStatusRefresher;
use App\Domain\Contracts\Terms\InvalidContractTerms;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Contracts\Terms\TermsChange;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\ContractScenario;
use Tests\Support\SigningScenario;
use Tests\TestCase;

/**
 * Recording terms: append-only entries credited to an instrument, validated as a whole, audited,
 * and applied to the status at once through the same refresh the daily job runs.
 */
final class ContractTermsTest extends TestCase
{
    use RefreshDatabase;

    private Contract $contract;

    private ContractInstrument $original;

    protected function setUp(): void
    {
        parent::setUp();

        $this->contract = ContractScenario::contractFor(ContractScenario::completed(SigningScenario::create()));
        $this->original = $this->contract->instruments()->firstOrFail();
    }

    public function test_setting_terms_appends_entries_audits_them_and_derives_the_status_at_once(): void
    {
        $change = $this->set([
            'effective_date' => '2027-01-01',
            'term_end' => '2027-12-31',
            'auto_renew' => false,
            'notice_period_days' => 30,
        ], 'Synthetic terms from the signed copy', today: '2027-12-10');

        $this->assertNotNull($change->changeId);
        $this->assertCount(4, $change->entries);
        $this->assertSame(ContractStatus::Expiring, $change->refresh?->derived->status);

        $contract = $this->contract->refresh();
        $this->assertSame(ContractStatus::Expiring, $contract->status);
        $this->assertSame('2027-01-01', $contract->effective_date);
        $this->assertSame('2027-12-31', $contract->current_term_end);
        $this->assertSame('2027-12-31', $contract->ends_on);
        $this->assertNull($contract->ended_at);

        $entry = ContractTerm::query()->where('field', 'term_end')->sole();
        $this->assertSame('2027-12-31', $entry->value);
        $this->assertSame((int) $this->original->getKey(), (int) $entry->instrument_id);
        $this->assertSame('Synthetic terms from the signed copy', $entry->note);
        $this->assertSame('user', $entry->set_by_type);
        $this->assertSame('Synthetic Terms Clerk', $entry->set_by_label);

        $audit = AuditEvent::query()->where('action', TermsRecorder::TERMS_SET)->sole();
        $this->assertSame($this->contract->public_id, $audit->payload['contract']);
        $this->assertSame($this->original->public_id, $audit->payload['instrument']);
        // MySQL's JSON type reorders object keys, so compare in key order.
        $termEnd = $audit->payload['changes']['term_end'];
        ksort($termEnd);
        $this->assertSame(['from' => null, 'to' => '2027-12-31', 'was_set' => false], $termEnd);
        $this->assertSame('0', $audit->payload['changes']['auto_renew']['to']);

        $statusChange = AuditEvent::query()->where('action', ContractStatusRefresher::STATUS_CHANGED)->sole();
        $this->assertSame('active', $statusChange->payload['from']);
        $this->assertSame('expiring', $statusChange->payload['to']);
    }

    public function test_a_correction_is_a_new_entry_and_an_unchanged_value_writes_nothing(): void
    {
        $this->set(['term_end' => '2027-12-31'], 'First reading', today: '2027-06-01');
        $this->set(['term_end' => '2028-12-31'], 'Corrected: the term is two years', today: '2027-06-01');

        $entries = ContractTerm::query()->where('field', 'term_end')->orderBy('id')->pluck('value')->all();
        $this->assertSame(['2027-12-31', '2028-12-31'], $entries);
        $this->assertSame('2028-12-31', $this->contract->refresh()->current_term_end);

        $unchanged = $this->set(['term_end' => '2028-12-31'], 'Again', today: '2027-06-01');
        $this->assertFalse($unchanged->changedAnything());
        $this->assertSame(2, ContractTerm::query()->count());
        $this->assertSame(2, AuditEvent::query()->where('action', TermsRecorder::TERMS_SET)->count());
    }

    public function test_entries_cannot_be_rewritten_or_deleted(): void
    {
        $this->set(['term_end' => '2027-12-31'], 'Synthetic', today: '2027-06-01');
        $entry = ContractTerm::query()->sole();

        try {
            $entry->update(['value' => '2030-01-01']);
            $this->fail('A term entry must not be updatable.');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('append-only', $refused->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $entry->delete();
    }

    public function test_every_problem_is_reported_at_once_and_nothing_is_written(): void
    {
        try {
            $this->set([
                'term_end' => '2027-02-30',
                'auto_renew' => 'sometimes',
                'renewal_term_months' => 0,
                'termination_effective_date' => '2027-03-01',
                'colour' => 'blue',
            ], 'Bad');
            $this->fail('Invalid terms should be refused.');
        } catch (InvalidContractTerms $invalid) {
            $this->assertSame(
                ['term_end', 'auto_renew', 'renewal_term_months', 'termination_effective_date', 'colour'],
                array_keys($invalid->errors),
            );
            $this->assertStringContainsString('only be set on a termination', $invalid->errors['termination_effective_date'][0]);
        }

        $this->assertSame(0, ContractTerm::query()->count());
        $this->assertSame(0, AuditEvent::query()->where('action', TermsRecorder::TERMS_SET)->count());
    }

    public function test_the_terms_are_checked_together_as_they_would_be(): void
    {
        $this->set(['effective_date' => '2027-01-01'], 'Start', today: '2027-06-01');

        try {
            $this->set(['term_end' => '2026-12-31'], 'Ends before it starts', today: '2027-06-01');
            $this->fail('A term ending before the effective date should be refused.');
        } catch (InvalidContractTerms $invalid) {
            $this->assertArrayHasKey('term_end', $invalid->errors);
        }

        try {
            $this->set(['auto_renew' => true, 'term_end' => '2027-12-31'], 'Renews, but for how long?', today: '2027-06-01');
            $this->fail('Auto-renew without a renewal term should be refused.');
        } catch (InvalidContractTerms $invalid) {
            $this->assertArrayHasKey('renewal_term_months', $invalid->errors);
        }

        $this->assertSame(1, ContractTerm::query()->count());
    }

    public function test_an_unended_contract_is_reopened_by_a_correction(): void
    {
        $this->set(['effective_date' => '2020-01-01', 'term_end' => '2020-12-31'], 'Old agreement', today: '2027-06-01');

        $ended = $this->contract->refresh();
        $this->assertSame(ContractStatus::Expired, $ended->status);
        $this->assertSame('2020-12-31', $ended->ended_at?->toDateString());

        $this->set(['term_end' => null], 'It never had a fixed end', today: '2027-06-01');

        $reopened = $this->contract->refresh();
        $this->assertSame(ContractStatus::Active, $reopened->status);
        $this->assertNull($reopened->ended_at);
        $this->assertNull($reopened->current_term_end);
    }

    /**
     * @param  array<string, mixed>  $terms
     */
    private function set(array $terms, string $note, ?string $today = null): TermsChange
    {
        $user = User::factory()->create(['name' => 'Synthetic Terms Clerk']);

        return app(TermsRecorder::class)->set(
            $this->original->refresh(),
            $terms,
            $note,
            AuditActor::user($user),
            $today === null ? null : TermDate::parse($today),
        );
    }
}

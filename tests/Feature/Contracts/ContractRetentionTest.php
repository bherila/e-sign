<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\ContractLegalHold;
use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Evidence\Retention\BlobPurger;
use App\Domain\Evidence\Retention\Exceptions\LegalHoldActive;
use App\Domain\Evidence\Retention\Exceptions\RetentionRefused;
use App\Domain\Evidence\Retention\LegalHold;
use App\Domain\Evidence\Retention\RecipientEraser;
use App\Domain\Evidence\Retention\RetentionPolicy;
use App\Domain\Evidence\Retention\RetentionSweeper;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ContractScenario;
use Tests\Support\RetentionScenario;
use Tests\Support\SigningScenario;
use Tests\TestCase;

/**
 * Retention for executed agreements that belong to a contract (docs/operations/retention.md).
 *
 * The window counts from the contract's end, not from the envelope's completion; a contract that
 * has not ended keeps every instrument's envelope; a hold on the contract covers them all; and an
 * envelope that belongs to no contract is swept exactly as before.
 */
final class ContractRetentionTest extends TestCase
{
    use RefreshDatabase;

    private SigningScenario $scenario;

    protected function setUp(): void
    {
        parent::setUp();

        config(['esign.retention.executed_documents_days' => 365]);
        $this->scenario = SigningScenario::create();
    }

    public function test_an_old_executed_envelope_of_an_active_contract_is_never_a_candidate(): void
    {
        $envelope = $this->completedDaysAgo(4_000);
        ContractScenario::contractFor($envelope);

        $plan = $this->sweeper()->plan($this->policy());

        $this->assertSame([], $plan->executedEnvelopes);
        $this->assertSame(1, $plan->anchoredEnvelopesRetained);
        $this->assertSame(0, $plan->heldEnvelopesExcluded);

        $outcome = $this->sweeper()->apply($plan, $this->policy(), AuditActor::console('test'));

        $this->assertSame(0, $outcome->executedEnvelopesSoftDeleted);
        $this->assertNotNull(Envelope::query()->find($envelope->getKey()));
    }

    public function test_an_envelope_without_a_contract_is_swept_as_before(): void
    {
        $standalone = $this->completedDaysAgo(400);
        $recent = $this->completedDaysAgo(100);

        $plan = $this->sweeper()->plan($this->policy());

        $this->assertSame([$standalone->public_id], array_column($plan->executedEnvelopes, 'public_id'));
        $this->assertSame(0, $plan->anchoredEnvelopesRetained);

        $this->sweeper()->apply($plan, $this->policy(), AuditActor::console('test'));

        $this->assertNull(Envelope::query()->find($standalone->getKey()));
        $this->assertNotNull(Envelope::query()->find($recent->getKey()));
    }

    public function test_the_window_counts_from_the_contracts_end(): void
    {
        $endedLongAgo = $this->completedDaysAgo(4_000);
        $this->endContract(ContractScenario::contractFor($endedLongAgo), 400);

        $endedRecently = $this->completedDaysAgo(4_000);
        $this->endContract(ContractScenario::contractFor($endedRecently), 100);

        $plan = $this->sweeper()->plan($this->policy());

        $this->assertSame([$endedLongAgo->public_id], array_column($plan->executedEnvelopes, 'public_id'));
        $this->assertSame(1, $plan->anchoredEnvelopesRetained);

        $this->sweeper()->apply($plan, $this->policy(), AuditActor::console('test'));

        $this->assertNull(Envelope::query()->find($endedLongAgo->getKey()));
        $this->assertNotNull(Envelope::query()->find($endedRecently->getKey()));
    }

    /**
     * The end comes from the terms: an expiry sets `ended_at` and the window starts there; a
     * correction that moves the term end into the future clears it and the envelope is kept
     * again.
     */
    public function test_terms_that_end_the_contract_release_its_envelope_and_a_correction_re_anchors_it(): void
    {
        $envelope = $this->completedDaysAgo(4_000);
        $contract = ContractScenario::contractFor($envelope);
        $instrument = $contract->instruments()->firstOrFail();
        $recorder = app(TermsRecorder::class);

        $recorder->set($instrument, [
            'effective_date' => RetentionScenario::daysAgo(3_000)->toDateString(),
            'term_end' => RetentionScenario::daysAgo(400)->toDateString(),
        ], 'Synthetic: the agreement ran out', AuditActor::console('test'));

        $contract->refresh();
        $this->assertSame(ContractStatus::Expired, $contract->status);
        $this->assertSame(RetentionScenario::daysAgo(400)->toDateString(), $contract->ended_at?->toDateString());
        $this->assertSame([$envelope->public_id], array_column($this->sweeper()->plan($this->policy())->executedEnvelopes, 'public_id'));

        $recorder->set($instrument, [
            'term_end' => CarbonImmutable::now()->addDays(100)->toDateString(),
        ], 'Corrected: the term was extended', AuditActor::console('test'));

        $contract->refresh();
        $this->assertNull($contract->ended_at);
        $this->assertSame(ContractStatus::Active, $contract->status);

        $plan = $this->sweeper()->plan($this->policy());
        $this->assertSame([], $plan->executedEnvelopes);
        $this->assertSame(1, $plan->anchoredEnvelopesRetained);
    }

    public function test_an_evergreen_contract_keeps_its_envelopes_indefinitely(): void
    {
        $envelope = $this->completedDaysAgo(4_000);
        $contract = ContractScenario::contractFor($envelope);

        app(TermsRecorder::class)->set($contract->instruments()->firstOrFail(), [
            'effective_date' => RetentionScenario::daysAgo(4_000)->toDateString(),
            'term_end' => null,
        ], 'Synthetic: no fixed end', AuditActor::console('test'));

        $this->assertNull($contract->refresh()->ended_at);
        $this->assertSame([], $this->sweeper()->plan($this->policy())->executedEnvelopes);
    }

    public function test_a_hold_on_the_contract_protects_its_envelope_even_after_the_contract_ended(): void
    {
        $envelope = $this->completedDaysAgo(4_000);
        $contract = ContractScenario::contractFor($envelope);
        $this->endContract($contract, 4_000);

        app(ContractLegalHold::class)->place($contract->refresh(), 'Dispute pending', AuditActor::console('test'));

        $plan = $this->sweeper()->plan($this->policy());

        $this->assertSame([], $plan->executedEnvelopes);
        $this->assertSame(1, $plan->heldEnvelopesExcluded);
        $this->assertTrue(app(LegalHold::class)->isHeld($envelope));

        $this->sweeper()->apply($plan, $this->policy(), AuditActor::console('test'));
        $this->assertNotNull(Envelope::query()->find($envelope->getKey()));
    }

    public function test_a_hold_on_the_contract_refuses_a_privacy_erasure_of_its_parties(): void
    {
        $envelope = $this->completedDaysAgo(10);
        $contract = ContractScenario::contractFor($envelope);
        app(ContractLegalHold::class)->place($contract, 'Preservation notice', AuditActor::console('test'));

        $recipient = $envelope->recipients()->firstOrFail();

        try {
            app(RecipientEraser::class)->erase($recipient, 'Erasure request', AuditActor::console('test'));
            $this->fail('An erasure on an envelope of a held contract should be refused.');
        } catch (LegalHoldActive $refusal) {
            $this->assertStringContainsString($contract->public_id, $refusal->getMessage());
        }
    }

    public function test_a_hold_on_the_contract_stops_the_blob_purge_of_an_envelope_already_removed(): void
    {
        $envelope = $this->completedDaysAgo(4_000);
        $contract = ContractScenario::contractFor($envelope);
        $envelope->delete();
        RetentionScenario::softDeletedDaysAgo($envelope, 90);

        app(ContractLegalHold::class)->place($contract, 'Notice arrived during the grace period', AuditActor::console('test'));

        $purger = app(BlobPurger::class);
        $plan = $purger->plan($this->policy());

        $this->assertTrue($plan[0]['held']);
        $this->assertSame(1, $purger->purge($plan, AuditActor::console('test'))['held_skipped']);
    }

    /**
     * The sweep removed the envelope of an expired contract, then, during the purge grace
     * period, its terms were corrected and it is back in force. The bytes stay, whether the
     * correction came before the purge plan was made or between the plan and the delete.
     */
    public function test_a_correction_during_the_grace_period_stops_the_blob_purge(): void
    {
        $envelope = $this->completedDaysAgo(4_000);
        $contract = ContractScenario::contractFor($envelope);
        $instrument = $contract->instruments()->firstOrFail();
        $recorder = app(TermsRecorder::class);

        $recorder->set($instrument, [
            'effective_date' => RetentionScenario::daysAgo(3_000)->toDateString(),
            'term_end' => RetentionScenario::daysAgo(400)->toDateString(),
        ], 'Synthetic: the agreement ran out', AuditActor::console('test'));
        $envelope->delete();
        RetentionScenario::softDeletedDaysAgo($envelope, 90);

        $purger = app(BlobPurger::class);
        $planBeforeCorrection = $purger->plan($this->policy());
        $this->assertNull($planBeforeCorrection[0]['retained']);

        $recorder->set($instrument, [
            'term_end' => CarbonImmutable::now()->addDays(100)->toDateString(),
        ], 'Corrected: the term was extended', AuditActor::console('test'));
        $this->assertNull($contract->refresh()->ended_at);

        $planAfterCorrection = $purger->plan($this->policy());
        $this->assertStringContainsString($contract->public_id, (string) $planAfterCorrection[0]['retained']);

        $result = $purger->purge($planBeforeCorrection, AuditActor::console('test'));
        $this->assertSame(1, $result['retained_skipped']);
        $this->assertSame(0, $result['purged']);
        $this->assertSame(0, $result['envelopes']);
        $this->assertSame(0, AuditEvent::query()->where('action', BlobPurger::PURGED)->count());
    }

    /** Rule 5: a contract can start naming the envelope between the plan and the deletion. */
    public function test_a_contract_recorded_after_the_plan_was_made_still_protects_the_envelope(): void
    {
        $envelope = $this->completedDaysAgo(4_000);
        $plan = $this->sweeper()->plan($this->policy());
        $this->assertCount(1, $plan->executedEnvelopes);

        $contract = ContractScenario::contractFor($envelope);
        $outcome = $this->sweeper()->apply($plan, $this->policy(), AuditActor::console('test'));

        $this->assertSame(0, $outcome->executedEnvelopesSoftDeleted);
        $this->assertStringContainsString($contract->public_id, implode("\n", $outcome->skipped));
        $this->assertNotNull(Envelope::query()->find($envelope->getKey()));
    }

    public function test_the_hold_is_placed_and_released_with_a_reason_and_an_audit_event(): void
    {
        $contract = ContractScenario::contractFor($this->completedDaysAgo(10));

        $this->artisan('esign:contracts:hold', ['action' => 'place', 'contract' => $contract->public_id])
            ->assertFailed();

        $this->artisan('esign:contracts:hold', ['action' => 'place', 'contract' => $contract->public_id, '--reason' => 'Dispute'])
            ->assertSuccessful();
        $this->assertNotNull($contract->refresh()->legal_hold_at);
        $this->assertSame('Dispute', $contract->legal_hold_reason);

        $this->expectPlacingTwiceToBeRefused($contract);

        $this->artisan('esign:contracts:hold', ['action' => 'release', 'contract' => $contract->public_id, '--reason' => 'Settled'])
            ->assertSuccessful();
        $this->assertNull($contract->refresh()->legal_hold_at);

        $this->assertSame(1, AuditEvent::query()->where('action', ContractLegalHold::PLACED)->count());
        $released = AuditEvent::query()->where('action', ContractLegalHold::RELEASED)->sole();
        $this->assertSame('Dispute', $released->payload['held_reason'] ?? null);
    }

    public function test_an_envelope_held_through_its_contract_cannot_be_released_on_its_own(): void
    {
        $envelope = $this->completedDaysAgo(10);
        $contract = ContractScenario::contractFor($envelope);
        app(ContractLegalHold::class)->place($contract, 'Dispute', AuditActor::console('test'));

        $legalHold = app(LegalHold::class);
        $this->assertTrue($legalHold->isHeld($envelope->refresh()));

        try {
            $legalHold->release($envelope, 'Wrong place', AuditActor::console('test'));
            $this->fail('Releasing an envelope whose hold is its contract\'s should be refused.');
        } catch (RetentionRefused $refusal) {
            $this->assertStringContainsString($contract->public_id, $refusal->getMessage());
        }

        $this->assertNotNull($contract->refresh()->legal_hold_at);
    }

    private function expectPlacingTwiceToBeRefused(Contract $contract): void
    {
        try {
            app(ContractLegalHold::class)->place($contract, 'Again', AuditActor::console('test'));
            $this->fail('A second hold should be refused.');
        } catch (RetentionRefused $refusal) {
            $this->assertStringContainsString($contract->public_id, $refusal->getMessage());
        }
    }

    private function completedDaysAgo(int $days): Envelope
    {
        $envelope = ContractScenario::completed($this->scenario);
        RetentionScenario::completedDaysAgo($envelope, $days);

        return $envelope->refresh();
    }

    private function endContract(Contract $contract, int $daysAgo): void
    {
        DB::table('contracts')->where('id', $contract->getKey())->update([
            'ended_at' => RetentionScenario::daysAgo($daysAgo)->toDateTimeString(),
        ]);
    }

    private function sweeper(): RetentionSweeper
    {
        return app(RetentionSweeper::class);
    }

    private function policy(): RetentionPolicy
    {
        return RetentionPolicy::fromConfig(config());
    }
}

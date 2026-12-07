<?php

declare(strict_types=1);

namespace Tests\Feature\Evidence\Retention;

use App\Domain\Contracts\ContractLegalHold;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Retention\ContractRetentionAnchors;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Evidence\Contracts\RetentionAnchors;
use App\Domain\Evidence\Finalization\Artifacts\Artifact;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use App\Domain\Evidence\Retention\BlobPurger;
use App\Domain\Evidence\Retention\Exceptions\LegalHoldActive;
use App\Domain\Evidence\Retention\Exceptions\RetentionRefused;
use App\Domain\Evidence\Retention\LegalHold;
use App\Domain\Evidence\Retention\RecipientEraser;
use App\Domain\Evidence\Retention\RetentionPolicy;
use App\Domain\Evidence\Retention\RetentionSweeper;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Sessions\InvitationIssuer;
use Carbon\CarbonImmutable;
use Fiber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\ContractScenario;
use Tests\Support\PausingArtifactStore;
use Tests\Support\PausingRetentionAnchors;
use Tests\Support\RetentionScenario;
use Tests\Support\SigningScenario;
use Tests\TestCase;

/**
 * Destruction and preservation race each other, and exactly one of them may win.
 *
 * Each test runs the destructive path in a Fiber, pauses it at a precise point — right after it
 * has read what it is about to rely on, or right after it has started destroying — does the
 * competing change in between, and resumes it. That is the interleaving two workers produce,
 * made deterministic.
 *
 * The test engine is one in-memory SQLite connection, on which `lockForUpdate()` compiles to
 * nothing and a transaction opened while another is paused nests inside it. So what these tests
 * prove is the half of the protocol that holds without locks: every decision is re-checked
 * against the row it is about to change, by a conditional write. On MySQL and MariaDB the row
 * locks taken in the protocol's order serialize the same pairs, and the conditional writes
 * confirm it (docs/operations/retention.md, "How retention and preservation are serialized").
 */
final class RetentionSerializationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The purger has read "not held" and is about to decide. A hold placed now reports success,
     * so the bytes must survive.
     */
    public function test_a_hold_that_lands_before_the_purge_decision_keeps_the_bytes(): void
    {
        $envelope = $this->softDeletedPastGrace();
        $paths = $this->artifactPaths();
        $this->pauseAnchorsAfter('holdReason');

        $purge = $this->purgeInFiber();
        $this->assertSame('holdReason', $purge->start());

        app(LegalHold::class)->place(Envelope::withTrashed()->findOrFail($envelope->getKey()), 'Preservation notice', AuditActor::console('test'));

        $purge->resume();
        $result = $purge->getReturn();

        $this->assertSame(0, $result['purged']);
        $this->assertSame(1, $result['held_skipped']);
        $this->assertObjectsPresent($paths);
        $this->assertSame(0, AuditEvent::query()->where('action', BlobPurger::PURGED)->count());
    }

    /**
     * The purger has recorded its decision and started deleting. A hold placed now cannot
     * preserve the bytes, so it must not say it did.
     */
    public function test_a_hold_placed_after_destruction_began_is_refused_and_says_why(): void
    {
        $envelope = $this->softDeletedPastGrace();
        $paths = $this->artifactPaths();
        app()->instance(ArtifactStore::class, new PausingArtifactStore(app(ArtifactStore::class)));

        $purge = $this->purgeInFiber();
        $this->assertSame('store', $purge->start());

        try {
            app(LegalHold::class)->place(Envelope::withTrashed()->findOrFail($envelope->getKey()), 'Preservation notice', AuditActor::console('test'));
            $this->fail('A hold placed after destruction began reported that it preserves the agreement.');
        } catch (RetentionRefused $refusal) {
            $this->assertStringContainsString($envelope->public_id, $refusal->getMessage());
            $this->assertStringContainsString('destruction', $refusal->getMessage());
        }

        $this->assertNull(Envelope::withTrashed()->findOrFail($envelope->getKey())->legal_hold_at);
        $this->assertSame(0, AuditEvent::query()->where('action', LegalHold::PLACED)->count());

        $purge->resume();

        $this->assertSame(3, $purge->getReturn()['purged']);
        $this->assertObjectsAbsent($paths);
    }

    /** The same, for a hold on the contract: it is placed, and names the envelope it cannot preserve. */
    public function test_a_contract_hold_placed_after_destruction_began_names_what_it_cannot_preserve(): void
    {
        config(['esign.retention.executed_documents_days' => 365]);
        $envelope = $this->softDeletedPastGrace();
        $contract = $this->endedContractFor($envelope);
        app()->instance(ArtifactStore::class, new PausingArtifactStore(app(ArtifactStore::class)));

        $purge = $this->purgeInFiber();
        $this->assertSame('store', $purge->start());

        $placed = app(ContractLegalHold::class)->place($contract->refresh(), 'Preservation notice', AuditActor::console('test'));

        $this->assertNotNull($contract->refresh()->legal_hold_at);
        $this->assertCount(1, $placed->notPreserved);
        $this->assertStringContainsString($envelope->public_id, $placed->notPreserved[0]);

        $event = AuditEvent::query()->where('action', ContractLegalHold::PLACED)->sole();
        $this->assertSame($placed->notPreserved, $event->payload['not_preserved']);

        $purge->resume();
        $this->assertSame(3, $purge->getReturn()['purged']);
    }

    /**
     * The purge decided, then crashed before deleting anything. The next run resumes the
     * destruction it committed to instead of re-deciding, and a hold placed in between is told
     * the truth.
     */
    public function test_a_purge_interrupted_after_its_decision_resumes_rather_than_re_deciding(): void
    {
        $envelope = $this->softDeletedPastGrace();
        $paths = $this->artifactPaths();
        $crashing = new PausingArtifactStore(app(ArtifactStore::class), static function (): void {
            throw new RuntimeException('Simulated crash after the decision.');
        });

        try {
            $this->purger(store: $crashing)->purge($this->purger()->plan($this->policy()), AuditActor::console('test'));
            $this->fail('The simulated crash did not happen.');
        } catch (RuntimeException $crash) {
            $this->assertSame('Simulated crash after the decision.', $crash->getMessage());
        }

        $this->assertObjectsPresent($paths);

        try {
            app(LegalHold::class)->place(Envelope::withTrashed()->findOrFail($envelope->getKey()), 'Arrived after the decision', AuditActor::console('test'));
            $this->fail('A hold placed after the decision reported that it preserves the agreement.');
        } catch (RetentionRefused $refusal) {
            $this->assertStringContainsString('destruction', $refusal->getMessage());
        }

        $result = $this->purger()->purge($this->purger()->plan($this->policy()), AuditActor::console('test'));

        $this->assertSame(3, $result['purged']);
        $this->assertObjectsAbsent($paths);
        $this->assertSame(1, AuditEvent::query()->where('action', BlobPurger::PURGED)->count());
        $this->assertSame(1, AuditEvent::query()->where('action', BlobPurger::PURGE_DECIDED)->count());

        // Finished, so it is not planned again.
        $this->assertNotNull(Envelope::withTrashed()->findOrFail($envelope->getKey())->purge_completed_at);
        $this->assertSame([], $this->purger()->plan($this->policy()));
    }

    /** The command says it too, on the line an operator reads. */
    public function test_the_contract_hold_command_lists_what_it_cannot_preserve(): void
    {
        config(['esign.retention.executed_documents_days' => 365]);
        $envelope = $this->softDeletedPastGrace();
        $contract = $this->endedContractFor($envelope);
        $crashing = new PausingArtifactStore(app(ArtifactStore::class), static function (): void {
            throw new RuntimeException('Simulated crash after the decision.');
        });

        try {
            $this->purger(store: $crashing)->purge($this->purger()->plan($this->policy()), AuditActor::console('test'));
            $this->fail('The simulated crash did not happen.');
        } catch (RuntimeException) {
            // The decision is recorded; no object was deleted.
        }

        $this->artisan('esign:contracts:hold', ['action' => 'place', 'contract' => $contract->public_id, '--reason' => 'Dispute'])
            ->expectsOutputToContain('except as listed below')
            ->expectsOutputToContain('Not preserved: envelope '.$envelope->public_id)
            ->assertSuccessful();

        $this->artisan('esign:hold:place', ['envelope' => $envelope->public_id, '--reason' => 'Dispute'])
            ->expectsOutputToContain('cannot be preserved')
            ->assertFailed();
    }

    /**
     * A correction puts the contract back in force while the purger is between reading that it
     * had ended and deciding. The correction wins and the bytes stay.
     */
    public function test_a_correction_that_extends_retention_before_the_decision_keeps_the_bytes(): void
    {
        config(['esign.retention.executed_documents_days' => 365]);
        $envelope = $this->softDeletedPastGrace();
        $contract = $this->endedContractFor($envelope);
        $paths = $this->artifactPaths();
        $this->pauseAnchorsAfter('retentionReason');

        $purge = $this->purgeInFiber();
        $this->assertSame('retentionReason', $purge->start());

        app(TermsRecorder::class)->set($contract->instruments()->firstOrFail(), [
            'term_end' => CarbonImmutable::now()->addDays(100)->toDateString(),
        ], 'Corrected: the term was extended', AuditActor::console('test'));
        $this->assertNull($contract->refresh()->ended_at);

        $purge->resume();
        $result = $purge->getReturn();

        $this->assertSame(0, $result['purged']);
        $this->assertSame(1, $result['retained_skipped']);
        $this->assertObjectsPresent($paths);
    }

    /**
     * The draft sweep has read "draft, never sent". The sender sends it and the first invitation
     * is issued before the sweep deletes. The envelope and its invitation survive.
     */
    public function test_a_send_that_commits_before_the_draft_delete_survives_the_sweep(): void
    {
        $scenario = SigningScenario::create()->bind();
        $draft = $scenario->preparedDraft();
        RetentionScenario::backdate('envelopes', (int) $draft->getKey(), ['created_at' => RetentionScenario::daysAgo(200)]);
        $this->pauseAnchorsAfter('holdReason');

        $plan = app(RetentionSweeper::class)->plan($this->policy());
        $this->assertSame([$draft->public_id], array_column($plan->abandonedEnvelopes, 'public_id'));

        $sweep = new Fiber(fn () => app(RetentionSweeper::class)->apply($plan, $this->policy(), AuditActor::console('test')));
        $this->assertSame('holdReason', $sweep->start());

        $scenario->machine()->send($draft->refresh());
        $recipient = $draft->recipients()->orderBy('order_index')->firstOrFail();
        app(InvitationIssuer::class)->issue($recipient);

        $sweep->resume();
        $outcome = $sweep->getReturn();

        $this->assertSame(0, $outcome->abandonedEnvelopesDeleted);
        $this->assertStringContainsString($draft->public_id, implode("\n", $outcome->skipped));
        $this->assertSame(EnvelopeState::Sent, Envelope::query()->findOrFail($draft->getKey())->state);
        $this->assertSame(1, DB::table('recipient_invitations')->where('envelope_id', $draft->getKey())->count());
        $this->assertGreaterThan(0, DB::table('envelope_recipients')->where('envelope_id', $draft->getKey())->count());
    }

    /** An erasure that read "not held" re-checks under the lock, so a hold that landed first stops it. */
    public function test_a_hold_that_lands_before_an_erasure_commits_stops_it(): void
    {
        $scenario = RetentionScenario::finalized();
        $envelope = $scenario->envelope->refresh();
        $recipient = $envelope->recipients()->orderBy('order_index')->firstOrFail();
        $email = $recipient->email;
        $this->pauseAnchorsAfter('holdReason');

        $erase = new Fiber(fn () => app(RecipientEraser::class)->erase($recipient, 'Erasure request', AuditActor::console('test')));
        $this->assertSame('holdReason', $erase->start());

        app(LegalHold::class)->place($envelope, 'Preservation notice', AuditActor::console('test'));

        try {
            $erase->resume();
            $this->fail('The erasure went ahead on an envelope placed under hold before it committed.');
        } catch (LegalHoldActive $refusal) {
            $this->assertStringContainsString($envelope->public_id, $refusal->getMessage());
        }

        $this->assertSame($email, $recipient->refresh()->email);
    }

    private function softDeletedPastGrace(): Envelope
    {
        $envelope = RetentionScenario::finalized()->envelope->refresh();
        RetentionScenario::completedDaysAgo($envelope, 4_000);
        $envelope->refresh()->delete();
        RetentionScenario::softDeletedDaysAgo($envelope, 45);

        return Envelope::withTrashed()->findOrFail($envelope->getKey());
    }

    /** A contract for the envelope whose terms ran out long ago, so it releases the envelope. */
    private function endedContractFor(Envelope $envelope): Contract
    {
        $contract = ContractScenario::contractFor($envelope);

        app(TermsRecorder::class)->set($contract->instruments()->firstOrFail(), [
            'effective_date' => RetentionScenario::daysAgo(3_000)->toDateString(),
            'term_end' => RetentionScenario::daysAgo(400)->toDateString(),
        ], 'Synthetic: the agreement ran out', AuditActor::console('test'));

        $this->assertNotNull($contract->refresh()->ended_at);

        return $contract;
    }

    private function pauseAnchorsAfter(string $method): void
    {
        app()->instance(RetentionAnchors::class, new PausingRetentionAnchors(app(ContractRetentionAnchors::class), $method));
    }

    private function purgeInFiber(): Fiber
    {
        $purger = $this->purger();
        $plan = $purger->plan($this->policy());
        $this->assertCount(1, $plan);

        return new Fiber(static fn (): array => $purger->purge($plan, AuditActor::console('test')));
    }

    private function purger(?ArtifactStore $store = null): BlobPurger
    {
        return $store === null ? app(BlobPurger::class) : app()->make(BlobPurger::class, ['store' => $store]);
    }

    private function policy(): RetentionPolicy
    {
        return RetentionPolicy::fromConfig(config());
    }

    /** @return list<string> */
    private function artifactPaths(): array
    {
        $paths = Artifact::query()->pluck('path')->all();
        $this->assertCount(3, $paths);

        return $paths;
    }

    /** @param  list<string>  $paths */
    private function assertObjectsPresent(array $paths): void
    {
        foreach ($paths as $path) {
            $this->assertTrue(Storage::disk('documents')->exists($path), $path.' was destroyed.');
        }
    }

    /** @param  list<string>  $paths */
    private function assertObjectsAbsent(array $paths): void
    {
        foreach ($paths as $path) {
            $this->assertFalse(Storage::disk('documents')->exists($path), $path.' survived.');
        }
    }
}

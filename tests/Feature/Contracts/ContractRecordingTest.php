<?php

declare(strict_types=1);

namespace Tests\Feature\Contracts;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\InstrumentSource;
use App\Domain\Contracts\Jobs\RecordEnvelopeContract;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Signing\Contracts\AnchorResolution;
use App\Domain\Signing\Contracts\EnvelopeEventSink;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\EnvelopeStateMachine;
use App\Domain\Signing\Models\Envelope;
use Illuminate\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Support\ContractScenario;
use Tests\Support\SigningFixtures;
use Tests\Support\SigningScenario;
use Tests\TestCase;

/**
 * Every completed envelope becomes a contract with an `original` instrument
 * (docs/contracts/README.md).
 *
 * Pinned: what is copied, that recording is idempotent, that it happens only after the
 * completion commits, and that nothing about recording a contract can fail or roll back the
 * completion it follows.
 */
final class ContractRecordingTest extends TestCase
{
    use RefreshDatabase;

    public function test_completing_an_envelope_through_the_applications_wiring_records_its_contract(): void
    {
        $scenario = SigningScenario::create();
        $envelope = $this->signedAndWaiting($scenario, ['title' => 'Synthetic supply agreement']);

        $this->wiredMachine($scenario)->markCompleted($envelope, 'artifacts/synthetic.pdf');

        $envelope->refresh();
        $instrument = ContractInstrument::query()->where('envelope_id', $envelope->getKey())->sole();
        $contract = $instrument->contract()->sole();

        $this->assertSame('Synthetic supply agreement', $contract->title);
        $this->assertSame($envelope->workspace_id, $contract->workspace_id);
        $this->assertSame(ContractStatus::Active, $contract->status);
        $this->assertSame([['name' => 'Example Signer', 'email' => 'signer@example.test']], $contract->counterparties);
        $this->assertNull($contract->reference);
        $this->assertNull($contract->ended_at);
        $this->assertSame([], $contract->raisedFlags());

        $this->assertSame(InstrumentKind::Original, $instrument->kind);
        $this->assertSame(InstrumentSource::Envelope, $instrument->source);
        $this->assertFalse($instrument->restates);
        $this->assertSame(1, $instrument->sequence);
        $this->assertSame($envelope->completed_at?->toIso8601String(), $instrument->executed_at?->toIso8601String());
        $this->assertNull($instrument->effective_at);
        $this->assertSame('system', $instrument->attached_by_type);
        $this->assertSame('contracts.completion', $instrument->attached_by_label);

        $created = AuditEvent::query()->where('action', ContractRecorder::CONTRACT_CREATED)->sole();
        $this->assertSame($envelope->public_id, $created->payload['from_envelope'] ?? null);
        $attached = AuditEvent::query()->where('action', ContractRecorder::INSTRUMENT_ATTACHED)->sole();
        $this->assertSame($contract->public_id, $attached->payload['contract'] ?? null);
        $this->assertSame('original', $attached->payload['kind'] ?? null);
        $this->assertSame($envelope->public_id, $attached->payload['envelope'] ?? null);
    }

    public function test_counterparties_are_the_signers_and_approvers_and_never_a_copy_recipient(): void
    {
        $scenario = SigningScenario::create();
        $envelope = ContractScenario::completed($scenario, ['field_schema' => SigningFixtures::sequentialTwoSigners()]);

        // The seller stands in for a copy recipient: received the document, is not a party.
        DB::table('envelope_recipients')
            ->where('envelope_id', $envelope->getKey())
            ->where('schema_recipient_id', 'seller')
            ->update(['designation' => 'cc']);

        $contract = ContractScenario::contractFor($envelope->refresh());

        $this->assertSame([['name' => 'Example Buyer', 'email' => 'buyer@example.test']], $contract->counterparties);
    }

    public function test_recording_the_same_envelope_again_changes_nothing(): void
    {
        $envelope = ContractScenario::completed(SigningScenario::create());

        $first = ContractScenario::contractFor($envelope);
        $second = ContractScenario::contractFor($envelope);
        (new RecordEnvelopeContract($envelope->public_id))->handle(app(ContractRecorder::class));

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame(1, Contract::query()->count());
        $this->assertSame(1, ContractInstrument::query()->count());
        $this->assertSame(1, AuditEvent::query()->where('action', ContractRecorder::CONTRACT_CREATED)->count());
    }

    public function test_an_envelope_that_has_not_completed_is_not_a_contract(): void
    {
        $scenario = SigningScenario::create();
        $envelope = $scenario->sent();

        $this->assertNull(app(ContractRecorder::class)->recordCompletedEnvelope($envelope, AuditActor::system('tests')));
        $this->assertSame(0, Contract::query()->count());
    }

    public function test_the_job_is_queued_only_after_the_completion_commits_and_never_for_a_rollback(): void
    {
        config()->set('queue.default', 'database');

        $scenario = SigningScenario::create();
        $committed = $this->signedAndWaiting($scenario);
        $rolledBack = $this->signedAndWaiting($scenario);

        DB::transaction(function () use ($scenario, $committed): void {
            $this->wiredMachine($scenario)->markCompleted($committed, 'artifacts/synthetic.pdf');

            $this->assertSame([], $this->queuedRecordings());
        });

        $this->assertSame([$committed->public_id], $this->queuedRecordings());

        try {
            DB::transaction(function () use ($scenario, $rolledBack): void {
                $this->wiredMachine($scenario)->markCompleted($rolledBack, 'artifacts/synthetic.pdf');

                throw new RuntimeException('The publication failed after the transition.');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame([$committed->public_id], $this->queuedRecordings());
    }

    /**
     * The completion is the fact; the contract is bookkeeping about it. A queue that refuses the
     * job must leave the completion committed, and the backfill picks the envelope up.
     */
    public function test_a_queue_that_refuses_the_job_never_fails_the_completion(): void
    {
        $this->refuseToQueueContractRecordings();
        Log::spy();

        $scenario = SigningScenario::create();
        $envelope = $this->signedAndWaiting($scenario);

        $this->wiredMachine($scenario)->markCompleted($envelope, 'artifacts/synthetic.pdf');

        $this->assertSame(EnvelopeState::Completed, $envelope->refresh()->state);
        $this->assertSame(0, Contract::query()->count());
        Log::shouldHaveReceived('warning')->once();

        $this->artisan('esign:contracts:backfill')->assertSuccessful();

        $this->assertSame(1, ContractInstrument::query()->where('envelope_id', $envelope->getKey())->count());
    }

    /**
     * A bus that refuses this module's job and passes everything else through, so the webhook
     * outbox and the finalization trigger behave exactly as they do in a deployment.
     */
    private function refuseToQueueContractRecordings(): void
    {
        $bus = new class(app(), static fn (?string $connection = null) => app('queue')->connection($connection)) extends BusDispatcher
        {
            public function dispatch($command): mixed
            {
                if ($command instanceof RecordEnvelopeContract) {
                    throw new RuntimeException('The queue is unavailable.');
                }

                return parent::dispatch($command);
            }
        };

        app()->instance(Dispatcher::class, $bus);
        app()->instance(BusDispatcher::class, $bus);
    }

    /**
     * A sent, fully signed envelope left in `finalizing`, ready for `markCompleted()`.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function signedAndWaiting(SigningScenario $scenario, array $overrides = []): Envelope
    {
        $envelope = $scenario->sent($overrides + ['field_schema' => SigningFixtures::singleSigner()]);
        $scenario->signAs($envelope, $scenario->recipient($envelope, 'signer'));

        $envelope->refresh();
        $this->assertSame(EnvelopeState::Finalizing, $envelope->state);

        return $envelope;
    }

    /** The state machine with the application's own sink, which is what has to record. */
    private function wiredMachine(SigningScenario $scenario): EnvelopeStateMachine
    {
        return new EnvelopeStateMachine(app(EnvelopeEventSink::class), $scenario->assurance, app(AnchorResolution::class));
    }

    /**
     * @return list<string>
     */
    private function queuedRecordings(): array
    {
        $ids = [];

        foreach (DB::table('jobs')->orderBy('id')->pluck('payload') as $payload) {
            /** @var array<string, mixed> $decoded */
            $decoded = (array) json_decode((string) $payload, true);

            if (($decoded['displayName'] ?? null) !== RecordEnvelopeContract::class) {
                continue;
            }

            /** @var array{command: string} $data */
            $data = $decoded['data'];
            $job = unserialize($data['command']);
            $this->assertInstanceOf(RecordEnvelopeContract::class, $job);
            $ids[] = $job->envelopePublicId;
        }

        return $ids;
    }
}

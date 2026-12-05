<?php

declare(strict_types=1);

namespace App\Domain\Contracts;

use App\Domain\Contracts\Jobs\RecordEnvelopeContract;
use App\Domain\Signing\Contracts\EnvelopeEventSink;
use App\Domain\Signing\Envelopes\EnvelopeEvent;
use App\Domain\Signing\Models\Envelope;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * What turns a completion into a contract.
 *
 * ## Why a sink
 *
 * The state machine publishes every transition through one port, and the Signing module owns
 * it; the Contracts module implements it the same way the finalization trigger does, so
 * Signing never learns that contracts exist. `App\Providers\ContractsServiceProvider` adds this
 * to the composite with `extend()`, after the audit sink, the webhook outbox, and the
 * finalization trigger.
 *
 * ## Why nothing here can fail a finalization
 *
 * {@see EnvelopeEventSink} runs inside the publishing transaction, and any throw from a sink
 * aborts it. That is right for the audit row and the outbox, and wrong for this: a completed,
 * sealed agreement must never be held back because its contract could not be recorded. So this
 * sink writes nothing inside the transaction. It registers one callback for after the commit,
 * and that callback only queues {@see RecordEnvelopeContract}, inside a `try` that reports and
 * swallows any failure. A rolled-back completion therefore queues nothing, a committed one
 * queues the job, and a queue that refuses the job leaves the completion untouched and the
 * envelope for `esign:contracts:backfill` to find within the hour.
 *
 * Only `signing_request.completed` is acted on. `markCompleted()` publishes it exactly once
 * per envelope, inside the transaction that publishes the artifacts, so a completion that is
 * reported is one whose executed PDF exists.
 */
final readonly class ContractRecordingTrigger implements EnvelopeEventSink
{
    public function __construct(private LoggerInterface $log) {}

    /**
     * @param  array<string, mixed>  $payload  Unused: the job carries only the envelope's public id.
     */
    public function record(Envelope $envelope, EnvelopeEvent $event, array $payload = []): void
    {
        if ($event !== EnvelopeEvent::Completed) {
            return;
        }

        $publicId = $envelope->public_id;
        $log = $this->log;

        DB::afterCommit(static function () use ($publicId, $log): void {
            try {
                RecordEnvelopeContract::dispatch($publicId);
            } catch (Throwable $failure) {
                // The completion has already committed and must stay committed. The hourly
                // backfill records this envelope's contract; the log says why it was late.
                $log->warning('contracts: recording the contract for a completed envelope failed; the backfill will retry it.', [
                    'envelope' => $publicId,
                    'exception' => $failure::class,
                    'message' => $failure->getMessage(),
                ]);
            }
        });
    }
}

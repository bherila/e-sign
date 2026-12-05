<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Jobs;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Signing\Models\Envelope;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Records the contract a just-completed envelope starts.
 *
 * Queued, after the completion has committed, so recording a contract can neither delay nor
 * fail the finalization that produced the agreement: by the time this runs the envelope is
 * `completed`, its artifacts are published, and its completion event is in the outbox.
 *
 * Retried by the queue, and safe to retry: {@see ContractRecorder} is idempotent on the
 * envelope. A job lost altogether — a worker killed before it ran, a purged queue — is picked
 * up by the hourly `esign:contracts:backfill`, which is the same call over every completed
 * envelope that has no instrument yet.
 *
 * The envelope is carried by public id, like `FinalizeEnvelope`, so the job decides from the
 * row as it is when it runs.
 */
final class RecordEnvelopeContract implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public readonly string $envelopePublicId) {}

    public function handle(ContractRecorder $recorder): void
    {
        // Including a soft-deleted envelope is pointless (retention cannot have reached one
        // this young) but harmless, and it keeps "the envelope disappeared" from becoming a
        // retry loop: no row at all is the only case that ends here.
        $envelope = Envelope::query()->withTrashed()->where('public_id', $this->envelopePublicId)->first();

        if ($envelope === null) {
            return;
        }

        $recorder->recordCompletedEnvelope($envelope, AuditActor::system('contracts.completion'));
    }
}

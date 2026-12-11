<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Finalization;

use App\Domain\Evidence\Finalization\Console\ResumeCommand;
use App\Domain\Evidence\Finalization\Jobs\FinalizeEnvelope;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Envelopes\EnvelopeStateMachine;
use App\Domain\Signing\Exceptions\SigningException;
use App\Domain\Signing\Models\Envelope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The bound on finalization attempts that ended without a result (issue #299).
 *
 * A worker that runs out of memory, is killed, or reaches the job's timeout throws nothing: the
 * process is simply gone. {@see EnvelopeFinalizer} never reaches its failure step, so the
 * envelope stays `finalizing`, and the only trace is the attempt's `finalization_runs` row,
 * written in step 1 and never finished. {@see ResumeCommand} re-dispatches such an envelope, which
 * is right for a crash that will not repeat and wrong for one that will: an envelope whose
 * finalization needs more memory than the worker has would be sent into the same exhaustion
 * every ten minutes, indefinitely, and nobody would be told.
 *
 * ## What counts
 *
 * An attempt counts when its run is unfinished (`started`, `rendered` or `uploaded`, with no
 * `finished_at`) **and** no worker can still be running it. Every attempt that ends normally
 * writes a result — `published`, or `failed` with `finished_at` — so it never counts, whether it
 * succeeded, failed visibly, lost a race, or failed transiently and was left for the sweep.
 *
 * "No worker can still be running it" is judged from the newest run's `started_at`, against
 * the later of two instants: the sweep's own resume window (the existing test for "nothing
 * appears to be working on it", {@see StalledFinalizations}) and the job's own timeout
 * ({@see FinalizeEnvelope::TIMEOUT_SECONDS}). A worker enforcing that timeout has stopped the job
 * by then, because its clock starts before the run row is written. Taking the later of the two
 * keeps a deployment that shortens the resume window from failing a slow worker that is still
 * sealing; the sweep re-dispatches it, as it always has, and the compare-and-swap sorts that out.
 *
 * Only attempts in a row count, newest first, stopping at the first one with a result. A
 * transient failure in between, or an operator's retry after a visible failure, starts the count
 * again; so does a retry after this bound, because giving up closes the dead runs out.
 *
 * ## Giving up
 *
 * Exactly the transition an ordinary failure takes: `markFinalizationFailed()` under the envelope
 * lock, so the same sink records it once — the audit trail, the webhook outbox, and the owners'
 * alert — with a reason that starts with {@see REASON}. The checks are repeated under that lock,
 * as {@see EnvelopeFinalizer} repeats its own: the envelope must still be `finalizing`, and the
 * runs counted must still be the newest ones. A worker that was alive after all and reaches its
 * publication afterwards finds the envelope `finalization_failed` and publishes nothing; one that
 * published first leaves the envelope `completed`, and this does nothing.
 *
 * No schema is involved. The count is read from the runs that already exist, so the previous
 * release, which never closes runs out, runs unchanged against the same tables.
 */
final readonly class AbandonedAttempts
{
    /** The machine-readable start of the failure reason, for operators and integrations to match on. */
    public const REASON = 'attempts_exhausted';

    /** The `esign.finalization.max_abandoned_attempts` default. See config/esign.php. */
    public const DEFAULT_LIMIT = 3;

    public function __construct(private EnvelopeStateMachine $stateMachine) {}

    /**
     * The instant before which an unfinished attempt can no longer be running.
     */
    public static function deadBefore(CarbonImmutable $now, int $resumeAfterMinutes): CarbonImmutable
    {
        return $now->subSeconds(max($resumeAfterMinutes * 60, FinalizeEnvelope::TIMEOUT_SECONDS));
    }

    /**
     * Move the envelope to `finalization_failed` if its last `$limit` attempts all ended without a
     * result. True when it did, and the envelope must not be dispatched again.
     */
    public function failIfExhausted(string $envelopePublicId, CarbonImmutable $deadBefore, int $limit): bool
    {
        $limit = max(1, $limit);

        try {
            return DB::transaction(function () use ($envelopePublicId, $deadBefore, $limit): bool {
                $locked = Envelope::query()->where('public_id', $envelopePublicId)->lockForUpdate()->first();

                if ($locked === null || $locked->state !== EnvelopeState::Finalizing) {
                    return false;
                }

                $runs = FinalizationRun::query()
                    ->where('envelope_id', $locked->getKey())
                    ->orderByDesc('generation')
                    ->limit($limit)
                    ->get();

                if ($runs->count() < $limit) {
                    return false;
                }

                // Generations are allocated in order, so the newest run started last.
                $newest = $runs->first();

                if ($newest === null || $newest->started_at->greaterThan($deadBefore)) {
                    return false;
                }

                foreach ($runs as $run) {
                    if (! self::endedWithoutResult($run)) {
                        return false;
                    }
                }

                $now = CarbonImmutable::now();

                foreach ($runs as $run) {
                    // `outputs` is kept: bytes an attempt proved durable before it died are still
                    // what a retry should publish (FinalizationRun::canSupplyBytesFor()).
                    $run->update([
                        'state' => FinalizationRunState::Failed->value,
                        'error' => 'This attempt ended without a result: the worker stopped before recording '
                            .'one, as it does when it runs out of memory, is killed, or reaches the job timeout. '
                            .'Closed by esign:finalization:resume after '.$limit.' such attempt(s) in a row.',
                        'finished_at' => $now,
                    ]);
                }

                $this->stateMachine->markFinalizationFailed($locked, self::reason($limit), $locked->version);

                return true;
            });
        } catch (SigningException|ModelNotFoundException) {
            // The envelope moved between the read and the transition, and nothing here committed.
            // Its current state is the legal outcome of whatever moved it.
            return false;
        }
    }

    private static function endedWithoutResult(FinalizationRun $run): bool
    {
        return $run->finished_at === null && in_array($run->state, [
            FinalizationRunState::Started,
            FinalizationRunState::Rendered,
            FinalizationRunState::Uploaded,
        ], true);
    }

    private static function reason(int $limit): string
    {
        return self::REASON.': the last '.$limit.' finalization attempt(s) each ended without a result. '
            .'The worker stopped before recording one, which is what running out of memory, being killed, '
            .'or reaching the job timeout looks like. Check the worker\'s memory and timeout '
            .'(docs/operations/capacity.md), then retry finalization.';
    }
}

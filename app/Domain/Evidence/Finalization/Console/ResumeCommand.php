<?php

declare(strict_types=1);

namespace App\Domain\Evidence\Finalization\Console;

use App\Domain\Evidence\Finalization\AbandonedAttempts;
use App\Domain\Evidence\Finalization\FinalizationTrigger;
use App\Domain\Evidence\Finalization\Jobs\FinalizeEnvelope;
use App\Domain\Evidence\Finalization\StalledFinalizations;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;

/**
 * The safety net under {@see FinalizationTrigger}.
 * Scheduled every five minutes in `routes/console.php`.
 *
 * The trigger dispatches once, after the last acceptance commits. Everything that can happen
 * to a queued job afterwards — a worker killed before it started, a `jobs` row lost with a
 * database restore, a queue purged during an incident, a bounded cPanel worker that stopped
 * being invoked — leaves an envelope in `finalizing` with nobody coming for it, and no
 * further transition will ever occur to notice. This command is the only thing that does.
 *
 * It is a prompt, not an authority: {@see FinalizeEnvelope} allocates its own generation
 * under the envelope lock, re-checks the state, and the publishing transaction's
 * compare-and-swap lets exactly one attempt publish. A re-dispatch for an envelope a worker
 * is quietly still finalizing therefore loses the race rather than corrupting anything, and a
 * retry that finds bytes already uploaded republishes those instead of re-sealing.
 *
 * What it never touches:
 *
 * - **`finalization_failed`.** A visible failure is retried by an operator with
 *   `EnvelopeStateMachine::retryFinalization()` and a fresh dispatch, deliberately
 *   (`docs/signing/state-machine.md`). Sweeping it here would turn one legible failure into a
 *   loop of them every five minutes.
 * - **Anything that already completed**, or is cancelled, declined, or expired.
 * - **An envelope whose newest run started inside the window.** That is a worker doing its
 *   job; sealing is slow.
 *
 * What it gives up on (issue #299): an envelope whose last
 * `esign.finalization.max_abandoned_attempts` attempts all ended without a result. A worker that
 * runs out of memory, is killed, or reaches the job timeout leaves no failure behind, only an
 * unfinished run, and re-dispatching an envelope that does that every time would repeat it every
 * ten minutes forever. {@see AbandonedAttempts} moves it to `finalization_failed` instead, through
 * the ordinary failure transition, and it is then the operator's like any other visible failure.
 */
final class ResumeCommand extends Command
{
    protected $signature = 'esign:finalization:resume';

    protected $description = 'Re-dispatch finalization for envelopes stuck in finalizing.';

    public function handle(StalledFinalizations $stalled, AbandonedAttempts $abandoned, Repository $config): int
    {
        $minutes = max(1, (int) $config->get('esign.finalization.resume_after_minutes', 10));
        $limit = max(1, (int) $config->get('esign.finalization.max_abandoned_attempts', AbandonedAttempts::DEFAULT_LIMIT));
        $now = CarbonImmutable::now();
        $waiting = $stalled->before($now->subMinutes($minutes));
        $deadBefore = AbandonedAttempts::deadBefore($now, $minutes);

        $dispatched = 0;
        $failed = 0;

        foreach (array_keys($waiting) as $envelopePublicId) {
            if ($abandoned->failIfExhausted($envelopePublicId, $deadBefore, $limit)) {
                $failed++;

                continue;
            }

            FinalizeEnvelope::dispatch($envelopePublicId);
            $dispatched++;
        }

        if ($failed > 0) {
            $this->components->warn(
                "Moved {$failed} envelope(s) to finalization_failed: their last {$limit} attempt(s) "
                .'each ended without a result ('.AbandonedAttempts::REASON.').'
            );
        }

        if ($waiting === []) {
            $this->components->info("No envelope has been waiting to finalize for more than {$minutes} minute(s).");
        } elseif ($dispatched > 0) {
            $this->components->info('Re-dispatched finalization for '.$dispatched.' envelope(s).');
        }

        return self::SUCCESS;
    }
}

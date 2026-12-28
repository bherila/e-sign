<?php

use App\Domain\Contracts\Console\BackfillContractsCommand;
use App\Domain\Contracts\Console\PruneUnusedUploadsCommand;
use App\Domain\Contracts\Console\RefreshContractStatusCommand;
use App\Domain\Delivery\Events\Console\ExpireCommand;
use App\Domain\Delivery\Events\Console\RemindCommand;
use App\Domain\Delivery\Health\SchedulerHeartbeat;
use App\Domain\Delivery\Relay\Console\RelayCommand;
use App\Domain\Evidence\Finalization\Console\ResumeCommand;
use App\Domain\Evidence\Sealing\Readiness\AttestSealReadiness;
use App\Domain\Identity\Enums\AuthMode;
use App\Domain\Integration\SendRequests\Console\SettleSendRequestsCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Refreshes the cache key the scheduler-heartbeat health probe reads (issue #16). If
// this stops updating, cron/`schedule:run` is not actually driving the scheduler.
Schedule::call(fn () => app(SchedulerHeartbeat::class)->record())
    ->everyMinute()
    ->name('health:scheduler-heartbeat');

/*
 * The two things about an envelope that only the clock can cause (issue #35).
 *
 * Expiry runs first and hourly, because an expiry that has arrived is a state the product
 * claims is true and every hour it is not applied is an hour a signer can still act on an
 * agreement that should have closed. Reminders run once a day: their own thresholds decide
 * who is due, so a daily pass is a floor on the delay and never a cause of a second message.
 *
 * `withoutOverlapping()` on both. On the cPanel profile cron can start a run while the last
 * one is still going; the row-level claims in the schedulers already make a double send
 * impossible, and this keeps the queue from filling with work that will decide to do nothing.
 */
Schedule::command(ExpireCommand::class)
    ->hourly()
    ->withoutOverlapping()
    ->name('signing:expire');

// Agent send requests past their time, or whose draft changed, are settled and audited (issue
// #252). Reads already report them as spent; this writes it down for the ones nobody touched.
Schedule::command(SettleSendRequestsCommand::class)
    ->hourly()
    ->withoutOverlapping()
    ->name('agents:settle-send-requests');

Schedule::command(RemindCommand::class)
    ->daily()
    ->withoutOverlapping()
    ->name('signing:remind');

/*
 * Native API idempotency keys expire after 24 hours
 * (App\Domain\Integration\Native\IdempotencyStore::TTL_HOURS) and are removed here.
 *
 * The table is operational scratch: without a prune it grows with every mutating API call
 * forever, and the replay guarantee only ever covers a day, so nothing of value is lost.
 * Hourly rather than daily so a busy deployment never carries more than an hour of dead rows.
 */
Schedule::command('esign:api:prune-idempotency-keys')
    ->hourly()
    ->withoutOverlapping()
    ->name('api:prune-idempotency-keys');

/*
 * Delegated access bookkeeping (docs/operations/delegated-access.md): expired assertion nonces,
 * and operation receipts older than the 30 days a provider may still ask about. The package
 * command never deletes a nonce that could still be replayed, and succeeds before the receipts
 * table exists.
 */
Schedule::command('bherila-auth:prune-delegated-nonces')
    ->daily()
    ->withoutOverlapping()
    ->name('delegated-access:prune');

/*
 * The agent authorization server's bookkeeping (issue #242): revoked OAuth codes and tokens at
 * the next run, expired ones a week past their expiry, and self-registered clients nobody has
 * used within the auth package's retention window, with their tokens. Both succeed with the
 * server switched off.
 */
Schedule::command('passport:purge')
    ->daily()
    ->withoutOverlapping()
    ->name('oauth:purge-tokens');

Schedule::command('bherila-auth:prune-dynamic-clients')
    ->daily()
    ->withoutOverlapping()
    ->name('oauth:prune-dynamic-clients');

/*
 * Refresh-token reuse detection's records (auth package v0.33.0): each token's family entry is
 * kept until that token expires, so a replayed refresh token is still recognized after
 * passport:purge removes its row. This deletes entries past their expiry and empty families.
 */
Schedule::command('bherila-auth:prune-refresh-token-families')
    ->daily()
    ->withoutOverlapping()
    ->name('oauth:prune-refresh-token-families');

/*
 * Accounts of one person that were merged at the identity provider: their binding here moves to
 * the subject they sign in with now (docs/operations/provider-identity.md). SSO mode only.
 */
Schedule::command('esign:identity:consume-merges')
    ->everyFiveMinutes()
    ->when(fn (): bool => AuthMode::current()->isSso())
    ->withoutOverlapping(30)
    ->runInBackground()
    ->name('identity:consume-merges');

/*
 * Re-read every published artifact once a week and check it still matches its row
 * (issue #40; docs/operations/retention.md), and every imported contract document whose bytes
 * are kept against its record's digest (docs/contracts/README.md).
 *
 * Weekly rather than daily because the work is proportional to the whole corpus — every
 * artifact is streamed back and re-hashed, and the executed PDFs are re-validated on top —
 * and the failure it exists to catch is slow: bit rot, a half-restored object store, an
 * object replaced out of band. Sunday at 03:10 keeps it away from the hourly expiry pass
 * and the daily reminder pass.
 *
 * The `artifact_integrity` readiness probe reads the row this records rather than doing the
 * work itself, and warns once the last completed run is older than
 * `esign.retention.verification_warn_days` (8, one day of slack past this schedule). So a
 * verification that stops running is visible, not just one that fails.
 */
Schedule::command('esign:artifacts:verify')
    ->weeklyOn(0, '03:10')
    ->withoutOverlapping()
    ->name('artifacts:verify');

/*
 * The safety net under the finalization trigger (issue #94).
 *
 * `App\Domain\Evidence\Finalization\FinalizationTrigger` queues the work when the last
 * recipient signs, and that is how every healthy finalization starts. This pass exists for
 * the job that never ran: a worker killed before it picked the job up, a `jobs` table
 * restored from a backup, a queue purged during an incident. Nothing further happens to an
 * envelope in `finalizing`, so no later transition would ever notice.
 *
 * Every five minutes because the wait is a signer's: the agreement is executed and only the
 * artifact is missing. The command itself only acts on envelopes that have been waiting
 * longer than `esign.finalization.resume_after_minutes` (default 10), so a tick never
 * interrupts a worker that is simply still sealing, and `finalization_failed` is left alone
 * for the operator's explicit retry. An envelope whose last
 * `esign.finalization.max_abandoned_attempts` attempts all died without a result (issue #299)
 * is moved to `finalization_failed` instead of being queued into the same death again.
 *
 * `withoutOverlapping()` for the same reason as the passes above: a slow tick on the cPanel
 * profile must not stack a second sweep queueing the same envelopes again. Re-dispatching is
 * safe — the publishing compare-and-swap decides the race — but it would fill the queue with
 * work that will decide to do nothing.
 */
Schedule::command(ResumeCommand::class)
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->name('finalization:resume');

/*
 * The safety net under every after-commit dispatch in the Delivery module
 * (docs/delivery/webhooks.md and docs/delivery/mail.md, "Durability").
 *
 * An outbox event, a webhook attempt, a message, and an envelope event's mail obligation are
 * all committed rows; the job that acts on each is dispatched after the commit, from memory,
 * and a process that dies in between leaves the row with nothing coming for it. This pass
 * reads the rows and finishes what the job would have: events never fanned out, envelope mail
 * never written, retries never written, and attempts and messages whose job is gone. It only
 * touches rows a full lease old (`esign.delivery.relay.lease_seconds`, default 300), so a
 * healthy queue is never second-guessed.
 *
 * Every minute because these are the waits a signer and a receiver feel: an invitation, a
 * completion webhook. Idempotent and claim-based, so two servers each running it, or an
 * overlapping tick, act on disjoint rows. `withoutOverlapping(10)` rather than the default
 * day-long mutex: a scheduler killed mid-pass must not switch recovery off until tomorrow.
 */
Schedule::command(RelayCommand::class)
    ->everyMinute()
    ->withoutOverlapping(10)
    ->name('delivery:relay');

/*
 * The safety net under the contract trigger (docs/contracts/README.md).
 *
 * `App\Domain\Contracts\ContractRecordingTrigger` queues one job per completion, after the
 * commit, and swallows a queue that refuses it so a completion is never held back by its
 * contract. This pass records a contract for every completed envelope that still has none —
 * a lost or refused job, and, on the first run after deploying the module, every envelope that
 * completed before it existed. Idempotent, so hourly costs one indexed query when there is
 * nothing to do.
 */
Schedule::command(BackfillContractsCommand::class)
    ->hourly()
    ->withoutOverlapping()
    ->name('contracts:backfill');

/*
 * Contract status from terms and the date (docs/contracts/README.md).
 *
 * A contract's terms are calendar dates, and the day one of them passes is the day its status
 * changes — active to expiring to expired, a termination taking effect, a term rolling over —
 * with no request to cause it. Daily, five minutes after midnight in the contracts zone
 * (`esign.contracts.timezone`), so a status flips on the first run of the day it becomes true.
 * The same refresh runs immediately whenever a term is changed, so this pass is only ever about
 * time. Idempotent: every webhook it publishes is recorded once per contract, event and period.
 */
Schedule::command(RefreshContractStatusCommand::class)
    ->dailyAt('00:05')
    ->timezone((string) config('esign.contracts.timezone', 'UTC'))
    ->withoutOverlapping()
    ->name('contracts:refresh-status');

/*
 * Upload-first contract import uploads that were never used (docs/contracts/README.md).
 *
 * An upload can be imported for 24 hours; one that never was is scratch that keeps a row and
 * usually a stored file forever. Once it has been expired for
 * `esign.contracts.unused_upload_grace_days` (default 7) the row goes, and the file with it unless
 * an imported document or an upload still waiting to be imported names the same bytes. Each
 * upload is decided under its own row lock with a conditional delete, so an import claiming it
 * wins or loses cleanly. Idempotent; daily is plenty for scratch.
 */
Schedule::command(PruneUnusedUploadsCommand::class)
    ->dailyAt('04:40')
    ->withoutOverlapping()
    ->name('contracts:prune-uploads');

/*
 * Seal readiness, re-checked on the worker (issue #37). Only where the key is mounted into the
 * worker alone (`ESIGN_SEAL_READINESS=attested`): queued, so the worker that holds the key runs
 * it, and every five minutes, inside the send gate's fifteen-minute freshness window.
 */
if (config('esign.seal.readiness') === 'attested') {
    Schedule::job(new AttestSealReadiness)
        ->everyFiveMinutes()
        ->name('seal:attest');
}

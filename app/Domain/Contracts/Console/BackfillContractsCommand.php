<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Console;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Records a contract for every completed envelope that does not have one yet.
 *
 * Two jobs in one command, because they are the same query:
 *
 * - **The backfill.** Envelopes completed before the Contracts module existed have no
 *   contract. Run once after deploying it (docs/contracts/README.md); the hourly schedule in
 *   `routes/console.php` also gets there on its own.
 * - **The safety net.** `ContractRecordingTrigger` queues one job per completion. A job lost
 *   to a killed worker, a purged queue, or a queue that refused it leaves a completed envelope
 *   without a contract, and nothing else would ever notice. Scheduled hourly for that reason,
 *   exactly as `esign:finalization:resume` is for finalization.
 *
 * Idempotent: an envelope is selected only while no instrument names it, and
 * {@see ContractRecorder} re-checks under the unique index, so running it twice — or alongside
 * the queued job — creates nothing twice. Chunked by id so a large corpus never loads at once.
 * One envelope failing is reported and counted and the rest continue; the exit code is a
 * failure if any did, so a scheduler alert has something to say.
 *
 * Soft-deleted envelopes are skipped: retention has already removed that agreement, and
 * creating a contract for it now would list something nobody can open.
 */
final class BackfillContractsCommand extends Command
{
    protected $signature = 'esign:contracts:backfill
        {--dry-run : List what would be recorded and record nothing}
        {--chunk=500 : Envelopes read per query}';

    protected $description = 'Record a contract for every completed envelope that does not have one yet';

    public function handle(ContractRecorder $recorder, LoggerInterface $log): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $chunk = max(1, min(5_000, (int) $this->option('chunk')));
        $actor = AuditActor::console('esign:contracts:backfill');

        $recorded = 0;
        $failed = 0;
        $pending = 0;

        $this->pendingEnvelopes()->chunkById($chunk, function (Collection $envelopes) use ($recorder, $log, $actor, $dryRun, &$recorded, &$failed, &$pending): void {
            foreach ($envelopes as $envelope) {
                /** @var Envelope $envelope */
                $pending++;

                if ($dryRun) {
                    $this->line(sprintf(
                        '  envelope %s completed %s: %s',
                        $envelope->public_id,
                        $envelope->completed_at?->toIso8601String() ?? 'unknown',
                        $envelope->title,
                    ));

                    continue;
                }

                try {
                    $recorder->recordCompletedEnvelope($envelope, $actor);
                    $recorded++;
                } catch (Throwable $failure) {
                    $failed++;
                    $log->error('contracts: the backfill could not record a contract for a completed envelope.', [
                        'envelope' => $envelope->public_id,
                        'exception' => $failure::class,
                        'message' => $failure->getMessage(),
                    ]);
                    $this->error(sprintf('envelope %s: %s', $envelope->public_id, $failure->getMessage()));
                }
            }
        });

        if ($dryRun) {
            $this->components->info(sprintf('Dry run. %d completed envelope(s) have no contract yet; nothing was recorded.', $pending));

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            $pending === 0
                ? 'Every completed envelope already has a contract.'
                : 'Recorded %d contract(s); %d failed.',
            $recorded,
            $failed,
        ));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * No eager-loaded recipients: the recorder reads them itself, under a lock, inside its
     * transaction, so an erasure between this chunk's read and the recording is honoured.
     *
     * @return Builder<Envelope>
     */
    private function pendingEnvelopes(): Builder
    {
        return Envelope::query()
            ->where('state', EnvelopeState::Completed->value)
            ->whereNotNull('completed_at')
            ->whereNotExists(static fn (QueryBuilder $query) => $query->from('contract_instruments')
                ->whereColumn('contract_instruments.envelope_id', 'envelopes.id'));
    }
}

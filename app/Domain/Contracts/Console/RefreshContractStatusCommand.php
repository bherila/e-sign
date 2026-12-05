<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Console;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Status\ContractStatusRefresher;
use App\Domain\Contracts\Terms\ContractClock;
use App\Domain\Identity\Audit\AuditActor;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Recomputes every contract's status for today and publishes the webhooks the new states call for.
 *
 * Time alone moves a contract: a term end passes, a notice deadline comes inside the lead time, a
 * termination takes effect, an auto-renewing term rolls over. Nothing else would notice, so this
 * runs daily (routes/console.php), just after midnight in `esign.contracts.timezone`.
 *
 * The work for each contract is {@see ContractStatusRefresher::refresh()}, the same call a term
 * change makes, in its own transaction under the contract's row lock. Idempotent and safe to run
 * concurrently: a second run on the same day writes nothing and publishes nothing, because each
 * webhook is recorded in `contract_notifications` under a unique (contract, event, period) key.
 * Chunked by id. One contract failing is logged and counted and the rest continue; the exit code
 * is a failure if any did.
 */
final class RefreshContractStatusCommand extends Command
{
    protected $signature = 'esign:contracts:refresh-status
        {--chunk=500 : Contracts read per query}';

    protected $description = 'Recompute every contract\'s status from its terms and publish contract webhooks';

    public function handle(ContractStatusRefresher $refresher, ContractClock $clock, LoggerInterface $log): int
    {
        $chunk = max(1, min(5_000, (int) $this->option('chunk')));
        $today = $clock->today();
        $actor = AuditActor::console('esign:contracts:refresh-status');

        $seen = 0;
        $changed = 0;
        $published = 0;
        $failed = 0;

        Contract::query()->chunkById($chunk, function (Collection $contracts) use ($refresher, $today, $actor, $log, &$seen, &$changed, &$published, &$failed): void {
            foreach ($contracts as $contract) {
                /** @var Contract $contract */
                $seen++;

                try {
                    $outcome = $refresher->refresh($contract, $today, $actor);
                    $changed += $outcome->statusChanged() ? 1 : 0;
                    $published += count($outcome->published);
                } catch (Throwable $failure) {
                    $failed++;
                    $log->error('contracts: the status refresh failed for a contract.', [
                        'contract' => $contract->public_id,
                        'exception' => $failure::class,
                        'message' => $failure->getMessage(),
                    ]);
                    $this->error(sprintf('contract %s: %s', $contract->public_id, $failure->getMessage()));
                }
            }
        });

        $this->components->info(sprintf(
            'Refreshed %d contract(s) as of %s (%s): %d changed status, %d webhook(s) published, %d failed.',
            $seen,
            $today->value,
            $clock->timezone(),
            $changed,
            $published,
            $failed,
        ));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

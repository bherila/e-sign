<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Console;

use App\Domain\Contracts\ContractLegalHold;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Evidence\Retention\Exceptions\RetentionRefused;
use App\Domain\Identity\Audit\AuditActor;
use Illuminate\Console\Command;

/**
 * Places or releases a legal hold on a contract, covering every instrument's envelope.
 *
 * A console command and not an HTTP route, for the reason `esign:hold:place` gives: a hold
 * answers something that happened outside the application, is placed by whoever administers
 * the deployment, and must not be reachable from a compromised workspace session.
 */
final class ContractHoldCommand extends Command
{
    protected $signature = 'esign:contracts:hold
        {action : place or release}
        {contract : The contract public id}
        {--reason= : Why. Required and recorded both ways.}';

    protected $description = 'Place or release a legal hold on a contract and every instrument in it';

    public function handle(ContractLegalHold $holds): int
    {
        $action = (string) $this->argument('action');
        $publicId = (string) $this->argument('contract');
        $reason = (string) $this->option('reason');

        if (! in_array($action, ['place', 'release'], true)) {
            $this->error('The action is place or release.');

            return self::FAILURE;
        }

        $contract = Contract::query()->where('public_id', $publicId)->first();

        if ($contract === null) {
            $this->error('No contract with public id '.$publicId.'.');

            return self::FAILURE;
        }

        $actor = AuditActor::console('esign:contracts:hold '.$action);

        try {
            $placed = $action === 'place' ? $holds->place($contract, $reason, $actor) : null;

            if ($placed === null) {
                $holds->release($contract, $reason, $actor);
            }
        } catch (RetentionRefused $refusal) {
            $this->error($refusal->getMessage());

            return self::FAILURE;
        }

        if ($placed === null) {
            $this->info(sprintf('The legal hold on contract %s has been released.', $contract->public_id));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Contract %s is under legal hold. No retention sweep, blob purge, or privacy erasure will touch any of its instruments until the hold is released%s.',
            $contract->public_id,
            $placed->notPreserved === [] ? '' : ', except as listed below',
        ));

        // Said every time it is true, so nobody reads the line above as covering these.
        foreach ($placed->notPreserved as $sentence) {
            $this->warn('Not preserved: '.$sentence.'.');
        }

        return self::SUCCESS;
    }
}

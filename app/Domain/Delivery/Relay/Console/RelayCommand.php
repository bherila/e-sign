<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Relay\Console;

use App\Domain\Delivery\Relay\DeliveryRelay;
use App\Domain\Delivery\Relay\RelayLease;
use App\Domain\Evidence\Retention\RestoreDrill;
use Illuminate\Console\Command;

/**
 * The safety net under every after-commit dispatch in the Delivery module.
 * Scheduled every minute in `routes/console.php`; {@see DeliveryRelay} has the design.
 *
 * Safe to run by hand at any time and as often as you like: every pass claims what it acts
 * on, and a pass with nothing to do reads a few indexed rows and writes nothing.
 */
final class RelayCommand extends Command
{
    protected $signature = 'esign:delivery:relay';

    protected $description = 'Recover webhook and mail delivery whose queued job was lost.';

    public function handle(DeliveryRelay $relay, RestoreDrill $restoreDrill): int
    {
        if ($restoreDrill->isActive()) {
            // A restored copy inherited real endpoints and real addresses. The outbound paths
            // refuse on their own; not even reaching them keeps the drill's logs quiet.
            $this->components->warn('This instance is a restored copy (ESIGN_RESTORE_DRILL); nothing is relayed.');

            return self::SUCCESS;
        }

        $report = $relay->run();

        if ($report->isEmpty()) {
            $this->components->info('Nothing to relay: no row has been waiting on a lost job for more than '.RelayLease::seconds().'s.');

            return self::SUCCESS;
        }

        $this->components->twoColumnDetail('Events fanned out', (string) $report->eventsFannedOut);
        $this->components->twoColumnDetail('Envelope events whose mail was written', (string) $report->mailIntentsScheduled);
        $this->components->twoColumnDetail('Retries written', (string) $report->retriesWritten);
        $this->components->twoColumnDetail('Webhook attempts dispatched again', (string) $report->deliveriesRedispatched);
        $this->components->twoColumnDetail('Messages dispatched again', (string) $report->mailRedispatched);

        if ($report->failures > 0) {
            $this->components->error($report->failures.' row(s) could not be relayed; each was reported. The next pass tries them again.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

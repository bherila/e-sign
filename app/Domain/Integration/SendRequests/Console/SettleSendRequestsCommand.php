<?php

declare(strict_types=1);

namespace App\Domain\Integration\SendRequests\Console;

use App\Domain\Integration\SendRequests\SendRequests;
use Illuminate\Console\Command;

/**
 * Settles agent send requests that are spent: past their time (`expired`), or no longer
 * describing their draft (`invalidated`). Scheduled hourly in `routes/console.php`.
 *
 * A prompt, not the authority: a read already reports a spent request as what it is, and every
 * action on a request or its draft settles it first (App\Domain\Integration\SendRequests\
 * SendRequests). This writes the state and its audit row for the requests nobody touched.
 */
final class SettleSendRequestsCommand extends Command
{
    protected $signature = 'esign:agents:settle-send-requests';

    protected $description = 'Expire agent send requests past their time, and invalidate those whose draft changed.';

    public function handle(SendRequests $requests): int
    {
        $counts = $requests->sweep();

        $this->components->info(sprintf(
            'Expired %d and invalidated %d send request(s).',
            $counts['expired'],
            $counts['invalidated'],
        ));

        return self::SUCCESS;
    }
}

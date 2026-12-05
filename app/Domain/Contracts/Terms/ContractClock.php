<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository;

/**
 * "Today" for contract terms: the calendar date in `esign.contracts.timezone` (UTC unless set).
 *
 * One zone for the whole deployment, so a contract's status never depends on who is looking at
 * it or where the worker runs. Everything that compares a term with the present asks here.
 */
final readonly class ContractClock
{
    public function __construct(private Repository $config) {}

    public function timezone(): string
    {
        $zone = (string) $this->config->get('esign.contracts.timezone', 'UTC');

        return $zone === '' ? 'UTC' : $zone;
    }

    public function today(): TermDate
    {
        return TermDate::fromInstant(CarbonImmutable::now(), $this->timezone());
    }

    public function leadDays(): int
    {
        return max(0, (int) $this->config->get('esign.contracts.expiring_lead_days', 30));
    }
}

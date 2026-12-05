<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Enums;

use App\Domain\Contracts\Status\ContractStatusRefresher;
use App\Domain\Contracts\Terms\StatusCalculator;

/**
 * Where a contract stands.
 *
 * Status is derived, never set: there is no endpoint, button, or command that writes one. It
 * is computed from the contract's effective terms, its instruments, and today's date by
 * {@see StatusCalculator}, and written only by
 * {@see ContractStatusRefresher} — right after a term changes and
 * once a day for every contract (docs/contracts/README.md).
 *
 * The column is a plain string (`contracts.status`), so adding a case needs no migration, and
 * a reader that switches on this enum must not assume the list is closed.
 */
enum ContractStatus: string
{
    /** Before the effective date. */
    case Pending = 'pending';

    /** In force. Also every contract with no terms recorded: nothing is known that says otherwise. */
    case Active = 'active';

    /**
     * In force, and something needs doing soon: inside the lead time before a term end that will
     * not renew, before a termination takes effect, or before the notice deadline of a term that
     * will renew.
     */
    case Expiring = 'expiring';

    /** The last term ended and did not renew. */
    case Expired = 'expired';

    /** A termination's effective date has arrived. */
    case Terminated = 'terminated';

    /**
     * Replaced by another contract. Reserved: nothing derives it yet, because no instrument kind
     * says "this contract replaces that one". Kept so the vocabulary does not change when one
     * does.
     */
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Active => 'Active',
            self::Expiring => 'Expiring',
            self::Expired => 'Expired',
            self::Terminated => 'Terminated',
            self::Superseded => 'Superseded',
        };
    }

    /** Whether the contract is over: it expired or was terminated. */
    public function hasEnded(): bool
    {
        return $this === self::Expired || $this === self::Terminated;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $status): string => $status->value, self::cases());
    }
}

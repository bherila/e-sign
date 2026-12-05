<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Enums;

/**
 * Where a contract stands.
 *
 * Status is derived, never set: there is no endpoint, button, or command that writes one, and
 * changing it means recording an instrument so the audit trail explains every change
 * (docs/contracts/README.md).
 *
 * Only `active` exists today, because it is the only status this release can know: a contract
 * has no terms yet, so nothing can be pending, expiring, expired, terminated, or superseded.
 * Terms add those cases and the daily job that materializes them. The column is a plain string
 * (`contracts.status`), so adding a case needs no migration, and a reader that switches on this
 * enum must not assume the list is closed.
 */
enum ContractStatus: string
{
    case Active = 'active';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $status): string => $status->value, self::cases());
    }
}

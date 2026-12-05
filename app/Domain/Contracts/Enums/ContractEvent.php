<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Enums;

/**
 * The webhook events the daily status refresh publishes through the outbox.
 *
 * Prefixed `esign.` because the outbox accepts only the upstream profile's names verbatim and
 * names of ours under that prefix (`App\Domain\Delivery\Webhooks\WebhookEventName`). Each is
 * published at most once per contract and period — the term end or termination it is about —
 * which `contract_notifications` enforces with a unique index. Payloads and timing are in
 * docs/contracts/README.md, "Webhooks".
 */
enum ContractEvent: string
{
    /** The contract became `expiring`. `data.reason` says why. */
    case Expiring = 'esign.contract.expiring';

    /** The notice deadline of a term that will renew came inside the lead time. */
    case NoticeDeadline = 'esign.contract.notice_deadline';

    /** The term rolled over: a new term period started by auto-renewal. */
    case Renewed = 'esign.contract.renewed';

    /** The last term ended without renewing. */
    case Expired = 'esign.contract.expired';

    /** A termination took effect. */
    case Terminated = 'esign.contract.terminated';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $event): string => $event->value, self::cases());
    }
}

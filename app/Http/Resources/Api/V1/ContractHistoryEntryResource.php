<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Domain\Contracts\History\ContractHistory;
use App\Domain\Identity\Audit\AuditEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One entry in a contract's history: what happened (`type`), when (`at`), who did it (`actor`:
 * kind and label, never an internal id), a sentence for people (`summary`), and the facts behind
 * it (`details`, shaped per type). Built from the audit event that recorded the change
 * ({@see ContractHistory}).
 *
 * @mixin AuditEvent
 */
class ContractHistoryEntryResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var AuditEvent $event */
        $event = $this->resource;

        return ContractHistory::present($event);
    }
}

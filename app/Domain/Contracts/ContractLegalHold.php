<?php

declare(strict_types=1);

namespace App\Domain\Contracts;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Evidence\Retention\Exceptions\RetentionRefused;
use App\Domain\Evidence\Retention\LegalHold;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use Carbon\CarbonImmutable;

/**
 * Places and releases a legal hold on a whole contract.
 *
 * The same restriction, with the same limits, as {@see LegalHold} on one envelope: a column every
 * deletion path consults and a pair of audit events, not bucket-enforced legal hold and not WORM.
 * What it adds is scope: a hold on the contract covers every instrument's envelope, including
 * ones attached after the hold was placed, because the deletion paths ask through
 * `Evidence\Contracts\RetentionAnchors` at the moment they run rather than copying the hold onto
 * each envelope.
 *
 * Placing twice and releasing nothing are refused, and a reason is required both ways, for the
 * reasons {@see LegalHold} gives.
 */
final readonly class ContractLegalHold
{
    public const PLACED = 'contracts.legal_hold.placed';

    public const RELEASED = 'contracts.legal_hold.released';

    public function __construct(private AuditRecorder $audit) {}

    /**
     * @throws RetentionRefused
     */
    public function place(Contract $contract, string $reason, AuditActor $actor): Contract
    {
        $reason = $this->normalizeReason($reason);

        if ($contract->isUnderLegalHold()) {
            throw new RetentionRefused(sprintf(
                'Contract %s has been under legal hold since %s (%s). Release it before placing a new '
                .'hold; overwriting the existing one would destroy the record of when preservation '
                .'was first required.',
                $contract->public_id,
                $contract->legal_hold_at?->toIso8601String() ?? 'an unrecorded time',
                $contract->legal_hold_reason ?? 'no reason recorded',
            ));
        }

        $placedAt = CarbonImmutable::now();

        $contract->forceFill([
            'legal_hold_at' => $placedAt,
            'legal_hold_reason' => $reason,
            'legal_hold_by' => $actor->label,
        ])->save();

        $this->audit->record($actor, self::PLACED, $contract, [
            'contract' => $contract->public_id,
            'workspace_id' => $contract->workspace_id,
            'reason' => $reason,
            'held_by' => $contract->legal_hold_by,
            'placed_at' => $placedAt->toIso8601String(),
        ]);

        return $contract;
    }

    /**
     * @throws RetentionRefused
     */
    public function release(Contract $contract, string $reason, AuditActor $actor): Contract
    {
        $reason = $this->normalizeReason($reason);

        if (! $contract->isUnderLegalHold()) {
            throw new RetentionRefused(sprintf(
                'Contract %s is not under legal hold, so there is nothing to release.',
                $contract->public_id,
            ));
        }

        $heldSince = $contract->legal_hold_at;
        $heldReason = $contract->legal_hold_reason;
        $heldBy = $contract->legal_hold_by;

        $contract->forceFill([
            'legal_hold_at' => null,
            'legal_hold_reason' => null,
            'legal_hold_by' => null,
        ])->save();

        $this->audit->record($actor, self::RELEASED, $contract, [
            'contract' => $contract->public_id,
            'workspace_id' => $contract->workspace_id,
            'reason' => $reason,
            'held_since' => $heldSince?->toIso8601String(),
            'held_reason' => $heldReason,
            'held_by' => $heldBy,
            'released_at' => CarbonImmutable::now()->toIso8601String(),
        ]);

        return $contract;
    }

    /**
     * @throws RetentionRefused
     */
    private function normalizeReason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new RetentionRefused(
                'A legal hold needs a reason. An unexplained hold is one the next operator cannot '
                .'safely release, and an unexplained release is one nobody can distinguish from a '
                .'mistake.',
            );
        }

        return mb_substr($reason, 0, LegalHold::MAX_REASON_LENGTH);
    }
}

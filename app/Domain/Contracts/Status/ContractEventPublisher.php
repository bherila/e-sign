<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Status;

use App\Domain\Contracts\Enums\ContractEvent;
use App\Domain\Contracts\Enums\ContractStatus;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractNotification;
use App\Domain\Contracts\Terms\DerivedStatus;
use App\Domain\Contracts\Terms\EffectiveTerms;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Delivery\Webhooks\OutboxWriter;
use App\Domain\Identity\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * The contract webhooks a derived status calls for, each published at most once.
 *
 * State-based rather than diff-based: given where the contract stands today, these are the
 * events that should have gone out for it, and any not yet recorded in `contract_notifications`
 * goes out now. So a refresh that runs twice publishes nothing the second time, a day the job
 * missed is caught up on the next run, and a correction that changes a date is a new period with
 * its own events. The caller holds the contract's row lock, which serializes two refreshes of one
 * contract; the unique index on `contract_notifications` is the backstop if anything else races.
 *
 * Runs inside the refresh transaction, as the outbox requires: the event, its notification row,
 * and the status it describes commit together.
 *
 * | Event | When | Period |
 * |---|---|---|
 * | `esign.contract.renewed` | the current term was reached by rolling over, and it has not ended | the new term end |
 * | `esign.contract.expiring` | status is `expiring` | the term end, or the termination date |
 * | `esign.contract.notice_deadline` | `expiring` because a renewing term's notice deadline is near | the term end |
 * | `esign.contract.expired` | status is `expired` | the term end |
 * | `esign.contract.terminated` | status is `terminated` | the termination date |
 */
final readonly class ContractEventPublisher
{
    public function __construct(private OutboxWriter $outbox) {}

    /**
     * @return list<string> The event names published by this call.
     */
    public function publish(Contract $contract, DerivedStatus $derived, EffectiveTerms $terms, TermDate $today): array
    {
        $published = [];

        foreach (self::due($derived) as [$event, $period, $extra]) {
            $exists = ContractNotification::query()
                ->where('contract_id', $contract->getKey())
                ->where('event', $event->value)
                ->where('period', $period)
                ->exists();

            if ($exists) {
                continue;
            }

            $workspace = $contract->workspace()->firstOrFail();
            assert($workspace instanceof Workspace);

            $outboxEvent = $this->outbox->record(
                $workspace,
                $event->value,
                self::payload($contract, $derived, $terms, $today) + $extra,
            );

            ContractNotification::query()->create([
                'contract_id' => $contract->getKey(),
                'event' => $event->value,
                'period' => $period,
                'outbox_event_id' => $outboxEvent->public_id,
                'emitted_at' => CarbonImmutable::now(),
            ]);

            $published[] = $event->value;
        }

        return $published;
    }

    /**
     * @return list<array{ContractEvent, string, array<string, mixed>}>
     */
    private static function due(DerivedStatus $derived): array
    {
        $due = [];
        $termPeriod = $derived->currentTermEnd !== null ? 'term_end:'.$derived->currentTermEnd->value : null;

        if ($derived->renewals > 0 && ! $derived->status->hasEnded() && $termPeriod !== null) {
            $due[] = [ContractEvent::Renewed, $termPeriod, ['previous_term_end' => $derived->previousTermEnd?->value]];
        }

        if ($derived->status === ContractStatus::Expiring) {
            $period = $derived->expiringReason === DerivedStatus::REASON_TERMINATION
                ? 'termination:'.$derived->terminatesOn?->value
                : $termPeriod;

            if ($period !== null) {
                $due[] = [ContractEvent::Expiring, $period, ['reason' => $derived->expiringReason]];
            }

            if ($derived->expiringReason === DerivedStatus::REASON_NOTICE_DEADLINE && $termPeriod !== null) {
                $due[] = [ContractEvent::NoticeDeadline, $termPeriod, []];
            }
        }

        if ($derived->status === ContractStatus::Expired && $derived->endedOn !== null) {
            $due[] = [ContractEvent::Expired, 'term_end:'.$derived->endedOn->value, []];
        }

        if ($derived->status === ContractStatus::Terminated && $derived->terminatesOn !== null) {
            $due[] = [ContractEvent::Terminated, 'termination:'.$derived->terminatesOn->value, []];
        }

        return $due;
    }

    /**
     * What every contract event carries. No counterparties: the event says what happened to
     * which contract, and a receiver that needs the parties reads `GET /contracts/{id}`.
     *
     * @return array<string, mixed>
     */
    public static function payload(Contract $contract, DerivedStatus $derived, EffectiveTerms $terms, TermDate $today): array
    {
        return [
            'contract' => [
                'id' => $contract->public_id,
                'reference' => $contract->reference,
                'title' => $contract->title,
                'status' => $derived->status->value,
                'effective_date' => $derived->effectiveDate?->value,
                'current_term_end' => $derived->currentTermEnd?->value,
                'will_renew' => $derived->willRenew,
                'notice_deadline' => $derived->noticeDeadline?->value,
                'terminates_on' => $derived->terminatesOn?->value,
                'ends_on' => $derived->endsOn?->value,
                'ended_on' => $derived->endedOn?->value,
                'terms' => $terms->valuesForJson(),
            ],
            'as_of' => $today->value,
        ];
    }
}

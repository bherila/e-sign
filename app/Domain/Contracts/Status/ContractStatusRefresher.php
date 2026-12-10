<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Status;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractTerm;
use App\Domain\Contracts\Terms\ContractClock;
use App\Domain\Contracts\Terms\DerivedStatus;
use App\Domain\Contracts\Terms\StatusCalculator;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Contracts\Terms\TermsSnapshot;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The one writer of a contract's status.
 *
 * Two callers and one code path: {@see TermsRecorder} calls it inside
 * the transaction that records a term change, so the status a person sees after saving is the
 * status the change produced; and `esign:contracts:refresh-status` calls it once a day for every
 * contract, because time alone moves a contract from active to expiring to expired.
 *
 * For one contract, inside one transaction holding its row lock: fold the terms, derive the
 * status for today (`no_documents`, with nothing else derived, when it holds no instrument at
 * all), write the status and the four derived dates, set or clear `ended_at`, audit a
 * change of status, and publish whatever webhooks the new state calls for. Idempotent: a second
 * run on the same day writes nothing and publishes nothing.
 *
 * ## `ended_at` drives retention
 *
 * It is set to the end date (the last term end, or the termination's effective date, at midnight
 * UTC) when the contract expires or is terminated, and cleared when a later correction means it
 * has not ended after all. Evidence's retention sweep counts the executed-document window from it
 * (`Retention\ContractRetentionAnchors`), so a corrected term end that moves into the future
 * re-anchors every instrument's envelope.
 */
final readonly class ContractStatusRefresher
{
    public const STATUS_CHANGED = 'contracts.status_changed';

    public function __construct(
        private ConnectionInterface $db,
        private ContractClock $clock,
        private ContractEventPublisher $events,
        private AuditRecorder $audit,
    ) {}

    public function refresh(Contract $contract, ?TermDate $today = null, ?AuditActor $actor = null): RefreshOutcome
    {
        $today ??= $this->clock->today();

        try {
            return $this->db->transaction(fn (): RefreshOutcome => $this->refreshLocked($contract, $today, $actor));
        } catch (UniqueConstraintViolationException) {
            // Another refresh published one of the same events between this one's check and its
            // insert. Everything this attempt wrote rolled back; run again against what the
            // winner committed, which now finds those events already recorded.
            return $this->db->transaction(fn (): RefreshOutcome => $this->refreshLocked($contract, $today, $actor));
        }
    }

    private function refreshLocked(Contract $contract, TermDate $today, ?AuditActor $actor): RefreshOutcome
    {
        /** @var Contract $locked */
        $locked = Contract::query()->whereKey($contract->getKey())->lockForUpdate()->firstOrFail();

        $instruments = ContractInstrument::query()->where('contract_id', $locked->getKey())->orderBy('sequence')->get();
        $snapshot = TermsSnapshot::of(
            $instruments,
            ContractTerm::forContract($locked->getKey())->get(),
            $this->clock->timezone(),
        );
        $terms = $snapshot->effectiveTerms();
        // Terms belong to instruments, so a contract holding none has no terms either; without
        // this it would read `active` — in force — with nothing on file to say so.
        $derived = $instruments->isEmpty()
            ? DerivedStatus::noDocuments()
            : StatusCalculator::calculate($terms, $snapshot->nonRenewalNotices(), $today, $this->clock->leadDays());

        $before = [
            'status' => $locked->status->value,
            'ended_at' => $locked->ended_at?->toDateString(),
        ];

        $locked->status = $derived->status;
        $locked->effective_date = $derived->effectiveDate?->value;
        $locked->current_term_end = $derived->currentTermEnd?->value;
        $locked->notice_deadline = $derived->noticeDeadline?->value;
        $locked->terminates_on = $derived->terminatesOn?->value;
        $locked->ends_on = $derived->endsOn?->value;
        $locked->ended_at = $derived->endedOn?->midnight();

        $changed = $locked->isDirty();

        if ($changed) {
            $locked->save();
        }

        $after = [
            'status' => $derived->status->value,
            'ended_at' => $derived->endedOn?->value,
        ];

        if ($before !== $after) {
            $this->audit->record($actor ?? AuditActor::system('contracts.status-refresh'), self::STATUS_CHANGED, $locked, [
                'contract' => $locked->public_id,
                'from' => $before['status'],
                'to' => $after['status'],
                'ended_at_from' => $before['ended_at'],
                'ended_at_to' => $after['ended_at'],
                'as_of' => $today->value,
                'derived' => $derived->toArray(),
            ]);
        }

        $published = $this->events->publish($locked, $derived, $terms, $today);

        $contract->setRawAttributes($locked->getAttributes(), true);

        return new RefreshOutcome($before['status'], $derived, $changed, $published);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Lifecycle;

use App\Domain\Contracts\ContractRecorder;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractEnvelopeLink;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Models\Envelope;
use Illuminate\Database\ConnectionInterface;

/**
 * Sending an envelope against an existing contract.
 *
 * ## Why the link lives here
 *
 * Signing and Preparation never depend on Contracts (`ModuleDirectionTest`), so the envelope
 * carries nothing about contracts. The link is a row of this module's own
 * ({@see ContractEnvelopeLink}), keyed by the envelope, written by whoever creates or corrects the
 * draft — the native API and the sender's pages, both through `Integration\Native\EnvelopeService`
 * — and read by {@see ContractRecorder} when the envelope completes,
 * through the completion sink this module already implements. Nothing new is added to Signing.
 *
 * ## Rules
 *
 * - Only while the envelope is a **draft**: once it is sent, the parties are reviewing a document
 *   whose place in a contract's history has been decided.
 * - The contract must be in the **envelope's own workspace**; any other is "not found", the same
 *   answer as one that does not exist.
 * - Whether the caller may write contracts is the caller's to check (`contracts:write` on the API,
 *   `manageContracts` on the pages), as for every other service here.
 * - Setting, changing and clearing are each audited on the contract concerned
 *   (`contracts.envelope_linked`, `contracts.envelope_unlinked`), so the contract's history shows
 *   an amendment being prepared before it is signed.
 */
final readonly class EnvelopeContractLinks
{
    public const LINKED = 'contracts.envelope_linked';

    public const UNLINKED = 'contracts.envelope_unlinked';

    public function __construct(
        private ConnectionInterface $db,
        private AuditRecorder $audit,
    ) {}

    /**
     * Link a draft to a contract, replacing any link it had.
     *
     * @throws ContractChangeRefused `envelope_not_draft`.
     * @throws InvalidContractChange `contract.id` when no such contract is in the workspace.
     */
    public function link(Envelope $envelope, EnvelopeLinkRequest $request, AuditActor $actor): ContractEnvelopeLink
    {
        return $this->db->transaction(function () use ($envelope, $request, $actor): ContractEnvelopeLink {
            $this->assertDraft($envelope);
            $contract = $this->contractFor($envelope, $request);

            $link = ContractEnvelopeLink::query()->where('envelope_id', $envelope->getKey())->first();
            $previous = $link === null ? null : [
                'contract_id' => (int) $link->contract_id,
                'kind' => $link->kind->value,
                'restates' => $link->restates,
                'effective_date' => $link->effectiveDate(),
            ];

            $wanted = [
                'contract_id' => (int) $contract->getKey(),
                'kind' => $request->kind->value,
                'restates' => $request->restates,
                'effective_date' => $request->effectiveOn?->value,
            ];

            if ($link !== null && $previous === $wanted) {
                return $link;
            }

            if ($link !== null && (int) $link->contract_id !== (int) $contract->getKey()) {
                $this->auditUnlinked($link, $envelope, $actor);
            }

            $link ??= new ContractEnvelopeLink(['workspace_id' => $envelope->workspace_id, 'envelope_id' => $envelope->getKey()]);
            $link->fill($wanted + [
                'linked_by_type' => $actor->type,
                'linked_by_id' => $actor->id,
                'linked_by_label' => $actor->label,
            ]);
            $link->save();

            $this->audit->record($actor, self::LINKED, $contract, [
                'contract' => $contract->public_id,
                'envelope' => $envelope->public_id,
                'envelope_title' => $envelope->title,
                'kind' => $request->kind->value,
                'restates' => $request->restates,
                'effective_date' => $request->effectiveOn?->value,
            ]);

            return $link->setRelation('contract', $contract);
        });
    }

    /**
     * Send the draft without a contract after all.
     *
     * @throws ContractChangeRefused `envelope_not_draft`.
     */
    public function unlink(Envelope $envelope, AuditActor $actor): void
    {
        $this->db->transaction(function () use ($envelope, $actor): void {
            // The envelope's lock first, as link() takes it, so the link read below is the one a
            // concurrent change committed: the row deleted and the contract audited are the same.
            $state = $this->lockEnvelope($envelope);
            $link = ContractEnvelopeLink::query()->where('envelope_id', $envelope->getKey())->first();

            if ($link === null) {
                return;
            }

            $this->refuseUnlessDraft($envelope, $state);
            $this->auditUnlinked($link, $envelope, $actor);
            $link->delete();
        });
    }

    public function linkFor(Envelope $envelope): ?ContractEnvelopeLink
    {
        return ContractEnvelopeLink::query()->where('envelope_id', $envelope->getKey())->with('contract')->first();
    }

    /**
     * The link as the envelope's API resource shows it, or null: the contract, the kind, and —
     * once the envelope has completed and been recorded — the instrument it became and the
     * contract that instrument is in now.
     *
     * An envelope sent against no contract has no link, and once it completes it starts one: it
     * is then described by the `original` instrument it became, so the envelope names the
     * contract it belongs to either way. Null only while nothing ties it to a contract.
     *
     * @return array{contract_id: string|null, kind: string, restates: bool, effective_date: string|null, instrument_id: string|null, instrument_contract_id: string|null}|null
     */
    public function describe(Envelope $envelope): ?array
    {
        $link = $this->linkFor($envelope);
        $instrument = ContractInstrument::query()->where('envelope_id', $envelope->getKey())->with('contract')->first();

        if ($link === null) {
            return $instrument === null ? null : [
                'contract_id' => $instrument->contract?->public_id,
                'kind' => $instrument->kind->value,
                'restates' => false,
                'effective_date' => null,
                'instrument_id' => $instrument->public_id,
                'instrument_contract_id' => $instrument->contract?->public_id,
            ];
        }

        return [
            'contract_id' => $link->contract?->public_id,
            'kind' => $link->kind->value,
            'restates' => $link->restates,
            'effective_date' => $link->effectiveDate(),
            'instrument_id' => $instrument?->public_id,
            'instrument_contract_id' => $instrument?->contract?->public_id,
        ];
    }

    /**
     * @throws ContractChangeRefused
     */
    private function assertDraft(Envelope $envelope): void
    {
        $this->refuseUnlessDraft($envelope, $this->lockEnvelope($envelope));
    }

    /** Lock the envelope's row and read its state as committed. */
    private function lockEnvelope(Envelope $envelope): mixed
    {
        return Envelope::query()->withTrashed()->whereKey($envelope->getKey())->lockForUpdate()->value('state');
    }

    /**
     * @throws ContractChangeRefused
     */
    private function refuseUnlessDraft(Envelope $envelope, mixed $state): void
    {
        if ($state !== EnvelopeState::Draft) {
            throw new ContractChangeRefused(
                ContractChangeRefused::NOT_DRAFT,
                'Which contract an envelope belongs to is decided while it is a draft. This one has been sent; '
                .'once it completes, move the instrument it becomes if it is in the wrong contract.',
                ['envelope_id' => $envelope->public_id],
            );
        }
    }

    /**
     * @throws InvalidContractChange
     */
    private function contractFor(Envelope $envelope, EnvelopeLinkRequest $request): Contract
    {
        $query = Contract::query()->where('workspace_id', $envelope->workspace_id);

        $contract = $request->contractId !== null
            ? $query->where('public_id', $request->contractId)->first()
            : $query->where('reference', $request->contractReference)->first();

        return $contract ?? throw InvalidContractChange::field(
            $request->contractId !== null ? 'contract.id' : 'contract.reference',
            'No contract with that '.($request->contractId !== null ? 'id' : 'reference').' exists in this workspace.',
        );
    }

    private function auditUnlinked(ContractEnvelopeLink $link, Envelope $envelope, AuditActor $actor): void
    {
        $contract = Contract::query()->find($link->contract_id);

        $this->audit->record($actor, self::UNLINKED, $contract, [
            'contract' => $contract?->public_id,
            'envelope' => $envelope->public_id,
            'envelope_title' => $envelope->title,
            'kind' => $link->kind->value,
        ]);
    }
}

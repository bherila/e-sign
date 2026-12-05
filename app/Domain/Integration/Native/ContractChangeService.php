<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use App\Domain\Contracts\History\ContractHistory;
use App\Domain\Contracts\Import\ImportRequestParser;
use App\Domain\Contracts\Import\InvalidImport;
use App\Domain\Contracts\Lifecycle\ContractChangeRefused;
use App\Domain\Contracts\Lifecycle\InstrumentMover;
use App\Domain\Contracts\Lifecycle\InvalidContractChange;
use App\Domain\Contracts\Lifecycle\NoticeRecorder;
use App\Domain\Contracts\Lifecycle\NoticeRequest;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Models\ContractInstrumentMove;
use App\Domain\Contracts\Terms\InvalidContractTerms;
use App\Domain\Identity\Audit\AuditEvent;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;
use InvalidArgumentException;

/**
 * Recording a notice, moving an instrument, and reading a contract's history, for the native API
 * and the contract page alike.
 *
 * Tenant-first, as everywhere on these surfaces: every contract and instrument is looked up inside
 * the workspace before anything else, so another tenant's id is a 404. The rules are the domain's
 * ({@see NoticeRecorder}, {@see InstrumentMover}, {@see ContractHistory}); this names the actor,
 * resolves ids, and hands back the contracts as they now read.
 */
final readonly class ContractChangeService
{
    public function __construct(
        private ContractCatalog $catalog,
        private NoticeRecorder $notices,
        private InstrumentMover $mover,
        private ContractHistory $history,
    ) {}

    /**
     * @param  array<string, mixed>  $input  `kind`, `effective_date`, `given_date`, `reason`, and on the API an
     *                                       inline base64 `document` with its `file_name`.
     * @return array{contract: Contract, instrument: ContractInstrument}
     *
     * @throws ApiException
     * @throws InvalidContractChange
     * @throws InvalidImport
     * @throws InvalidContractTerms
     */
    public function recordNotice(
        Workspace $workspace,
        string $contractId,
        array $input,
        ?string $documentBytes = null,
        ?string $fileName = null,
        ?ServiceCredential $credential = null,
        ?User $person = null,
    ): array {
        $contract = $this->catalog->find($workspace, $contractId);

        if ($documentBytes === null && is_string($input['document'] ?? null) && trim($input['document']) !== '') {
            try {
                $documentBytes = ImportRequestParser::decode($input['document']);
            } catch (InvalidArgumentException $invalid) {
                throw InvalidContractChange::field('document', $invalid->getMessage());
            }

            if (strlen($documentBytes) > ImportRequestParser::MAX_INLINE_BYTES) {
                throw InvalidContractChange::field('document', 'A document sent inline may be at most 4.5 MB.');
            }

            $fileName ??= is_string($input['file_name'] ?? null) ? $input['file_name'] : null;
        }

        $instrument = $this->notices->record(
            $contract,
            NoticeRequest::fromInput($input, $documentBytes, $fileName),
            ContractImportService::actor($credential, $person),
        );

        return [
            'contract' => $this->catalog->find($workspace, $contractId),
            'instrument' => $instrument,
        ];
    }

    /**
     * Move one instrument to another contract in the workspace, named by id or by reference.
     *
     * @return array{move: ContractInstrumentMove, from: Contract, to: Contract}
     *
     * @throws ApiException
     * @throws ContractChangeRefused
     * @throws InvalidContractChange
     */
    public function move(
        Workspace $workspace,
        string $contractId,
        string $instrumentId,
        ?string $toContractId,
        ?string $toReference,
        string $reason,
        ?ServiceCredential $credential = null,
        ?User $person = null,
    ): array {
        $from = $this->catalog->find($workspace, $contractId);

        $instrument = $from->instruments->first(
            static fn (ContractInstrument $candidate): bool => $candidate->public_id === $instrumentId,
        ) ?? throw ApiException::notFound('instrument');

        $toContractId = self::filled($toContractId);
        $toReference = self::filled($toReference);

        if (($toContractId === null) === ($toReference === null)) {
            throw InvalidContractChange::field('to_contract_id', 'Name the contract to move it to by to_contract_id or by to_contract_reference: exactly one.');
        }

        $query = Contract::query()->where('workspace_id', $workspace->getKey());
        $to = $toContractId !== null
            ? $query->where('public_id', $toContractId)->first()
            : $query->where('reference', $toReference)->first();

        if ($to === null) {
            throw InvalidContractChange::field(
                $toContractId !== null ? 'to_contract_id' : 'to_contract_reference',
                'No contract with that '.($toContractId !== null ? 'id' : 'reference').' exists in this workspace.',
            );
        }

        $move = $this->mover->move($instrument, $to, $reason, ContractImportService::actor($credential, $person));

        return [
            'move' => $move,
            'from' => $this->catalog->find($workspace, $from->public_id),
            'to' => $this->catalog->find($workspace, $to->public_id),
        ];
    }

    /**
     * One page of the contract's history, oldest first.
     *
     * @return array{contract: Contract, page: Page<AuditEvent>}
     *
     * @throws ApiException
     */
    public function history(Workspace $workspace, string $contractId, ?string $cursor, int $limit): array
    {
        $contract = Contract::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('public_id', $contractId)
            ->first() ?? throw ApiException::notFound('contract');

        return [
            'contract' => $contract,
            'page' => Page::keyset($this->history->query($contract), $cursor, $limit),
        ];
    }

    private static function filled(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}

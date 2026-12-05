<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use App\Domain\Contracts\Models\Contract;
use App\Domain\Contracts\Models\ContractInstrument;
use App\Domain\Contracts\Terms\InvalidContractTerms;
use App\Domain\Contracts\Terms\TermsRecorder;
use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Credentials\ServiceCredential;
use App\Domain\Identity\Models\Workspace;
use App\Models\User;

/**
 * Setting an instrument's terms from the native API and from the contract page alike.
 *
 * Resolution is tenant-first, as everywhere on these surfaces: the contract is looked up inside
 * the workspace and the instrument inside the contract, so another tenant's id — or an instrument
 * of a different contract — is a 404, never a write. The rules are the domain's
 * ({@see TermsRecorder}); this only names the actor and hands back the contract as it now reads.
 */
final readonly class ContractTermsService
{
    public function __construct(
        private ContractCatalog $catalog,
        private TermsRecorder $recorder,
    ) {}

    /**
     * @param  array<string, mixed>  $terms
     *
     * @throws ApiException `not_found` for a contract or instrument outside the workspace.
     * @throws InvalidContractTerms
     */
    public function set(
        Workspace $workspace,
        string $contractId,
        string $instrumentId,
        array $terms,
        ?string $note,
        ?ServiceCredential $credential = null,
        ?User $person = null,
    ): Contract {
        $contract = $this->catalog->find($workspace, $contractId);

        $instrument = $contract->instruments->first(
            static fn (ContractInstrument $candidate): bool => $candidate->public_id === $instrumentId,
        ) ?? throw ApiException::notFound('instrument');

        $this->recorder->set($instrument, $terms, $note, self::actor($credential, $person));

        return $this->catalog->find($workspace, $contractId);
    }

    private static function actor(?ServiceCredential $credential, ?User $person): AuditActor
    {
        if ($person !== null) {
            return AuditActor::user($person);
        }

        return $credential === null
            ? AuditActor::system('integration.native')
            : AuditActor::system('integration.native credential '.$credential->prefix);
    }
}

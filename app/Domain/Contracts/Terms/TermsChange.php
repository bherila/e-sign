<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Terms;

use App\Domain\Contracts\Models\ContractTerm;
use App\Domain\Contracts\Status\RefreshOutcome;

/**
 * What {@see TermsRecorder::set()} wrote. A call that changed nothing has no change id, no
 * entries, and no refresh.
 */
final readonly class TermsChange
{
    /**
     * @param  list<ContractTerm>  $entries
     */
    public function __construct(
        public ?string $changeId,
        public array $entries,
        public ?RefreshOutcome $refresh,
    ) {}

    public function changedAnything(): bool
    {
        return $this->entries !== [];
    }
}

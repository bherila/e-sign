<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Domain\Identity\Enums\WorkspacePermission;

/**
 * Sending a draft. The roles that may create envelopes may send and cancel them; whether the
 * transition is legal from the envelope's state is the state machine's to decide.
 */
class ManageAgreementRequest extends AgreementRequest
{
    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::CreateEnvelopes;
    }
}

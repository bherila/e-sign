<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Domain\Signing\Envelopes\EnvelopeStateMachine;

/**
 * Cancelling an agreement, with an optional reason that is recorded with the cancellation.
 */
class CancelAgreementRequest extends ManageAgreementRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['sometimes', 'nullable', 'string', 'max:'.EnvelopeStateMachine::MAX_REASON_LENGTH],
        ];
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) && trim($reason) !== '' ? trim($reason) : null;
    }
}

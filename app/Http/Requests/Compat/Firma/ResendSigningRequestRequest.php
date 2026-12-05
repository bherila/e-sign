<?php

declare(strict_types=1);

namespace App\Http\Requests\Compat\Firma;

/**
 * `POST /signing-requests/{id}/resend`. `recipient_ids` is required with at least one entry,
 * as upstream's body is; `custom_message` is accepted only so that a non-empty one can be
 * refused by name (App\Domain\Integration\Firma\SigningRequestResend).
 */
class ResendSigningRequestRequest extends FirmaRequest
{
    /** No envelope has anywhere near this many parties; past it the body is not a resend. */
    private const MAX_RECIPIENTS = 100;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'recipient_ids' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_RECIPIENTS],
            'recipient_ids.*' => ['required', 'string', 'max:64', 'distinct'],
            'custom_message' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return list<string>
     */
    public function recipientIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->validated('recipient_ids');

        return array_values($ids);
    }

    public function customMessage(): ?string
    {
        $message = $this->validated('custom_message');

        return is_string($message) && trim($message) !== '' ? $message : null;
    }
}

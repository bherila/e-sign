<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

/**
 * PATCH /workspaces/{workspace}/agreements/{envelope}/recipients/{recipient}/contact — a
 * recipient's name or address corrected after send (docs/delivery/mail.md).
 *
 * Both are required, so the request says exactly what the recipient should be called and where
 * they should be written to; whether the correction is allowed is the state machine's to decide.
 */
class CorrectRecipientContactRequest extends ManageAgreementRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
        ];
    }

    public function contactName(): string
    {
        return trim((string) $this->validated('name'));
    }

    public function contactEmail(): string
    {
        return trim((string) $this->validated('email'));
    }
}

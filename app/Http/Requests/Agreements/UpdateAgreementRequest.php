<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Http\Requests\BoundsSigningCollections;

/**
 * PATCH /workspaces/{workspace}/agreements/{envelope} — correcting a draft.
 *
 * Exactly what `PATCH /api/v1/envelopes/{id}` corrects: the parties' contact details and the
 * sender's prefills. The parties themselves, the documents and the settings are part of what
 * was created; changing them is a new draft (the service refuses anything but a draft).
 */
class UpdateAgreementRequest extends ManageAgreementRequest
{
    use BoundsSigningCollections;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'values' => ['sometimes', 'array'],
            'recipients' => ['sometimes', 'array'],
            'recipients.*.id' => ['required', 'string', 'max:128'],
            'recipients.*.name' => ['nullable', 'string', 'max:255'],
            'recipients.*.email' => ['nullable', 'string', 'email', 'max:255'],
            'send' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function prefills(): array
    {
        $values = $this->validated('values');

        return is_array($values) ? $values : [];
    }

    /**
     * @return list<array{id: string, name?: string|null, email?: string|null}>
     */
    public function recipientCorrections(): array
    {
        $recipients = $this->validated('recipients');

        return is_array($recipients) ? array_values(array_map(static fn (array $recipient): array => [
            'id' => (string) $recipient['id'],
            'name' => isset($recipient['name']) ? (string) $recipient['name'] : null,
            'email' => isset($recipient['email']) ? (string) $recipient['email'] : null,
        ], $recipients)) : [];
    }

    public function sendNow(): bool
    {
        return $this->boolean('send');
    }
}

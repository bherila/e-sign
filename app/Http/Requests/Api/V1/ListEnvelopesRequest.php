<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Integration\Native\EnvelopeCatalog;
use App\Domain\Signing\Envelopes\EnvelopeState;
use Carbon\CarbonImmutable;

/**
 * `GET /api/v1/envelopes` — the credential's workspace's envelopes, newest first.
 *
 * `state` is a comma-separated list of envelope states; an unknown one is a `422` naming the
 * alternatives (EnvelopeCatalog::parseStates). `q` matches the title and the parties' names
 * and addresses as a plain substring. `created_from`/`created_before` and
 * `completed_from`/`completed_before` are half-open ranges (EnvelopeCatalog::parseInstant), and
 * `recipient_email` is one recipient's exact address, compared case-insensitively.
 */
class ListEnvelopesRequest extends ApiPaginatedRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return parent::rules() + [
            'state' => ['sometimes', 'nullable', 'string', 'max:255'],
            'q' => ['sometimes', 'nullable', 'string', 'max:'.EnvelopeCatalog::MAX_SEARCH_LENGTH],
            'created_from' => ['sometimes', 'nullable', 'string', 'max:40'],
            'created_before' => ['sometimes', 'nullable', 'string', 'max:40'],
            'completed_from' => ['sometimes', 'nullable', 'string', 'max:40'],
            'completed_before' => ['sometimes', 'nullable', 'string', 'max:40'],
            'recipient_email' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    public function createdFrom(): ?CarbonImmutable
    {
        return $this->instant('created_from');
    }

    public function createdBefore(): ?CarbonImmutable
    {
        return $this->instant('created_before');
    }

    public function completedFrom(): ?CarbonImmutable
    {
        return $this->instant('completed_from');
    }

    public function completedBefore(): ?CarbonImmutable
    {
        return $this->instant('completed_before');
    }

    public function recipientEmail(): ?string
    {
        $email = $this->query('recipient_email');

        return is_string($email) && trim($email) !== '' ? trim($email) : null;
    }

    private function instant(string $parameter): ?CarbonImmutable
    {
        $value = $this->query($parameter);

        return EnvelopeCatalog::parseInstant($parameter, is_string($value) ? $value : null);
    }

    /**
     * @return list<EnvelopeState>
     */
    public function states(): array
    {
        $state = $this->query('state');

        return EnvelopeCatalog::parseStates(is_string($state) ? $state : null);
    }

    public function search(): ?string
    {
        $q = $this->query('q');

        return is_string($q) && trim($q) !== '' ? trim($q) : null;
    }
}

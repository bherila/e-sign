<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Integration\Native\EnvelopeCatalog;
use App\Domain\Signing\Envelopes\EnvelopeState;

/**
 * `GET /api/v1/envelopes` — the credential's workspace's envelopes, newest first.
 *
 * `state` is a comma-separated list of envelope states; an unknown one is a `422` naming the
 * alternatives (EnvelopeCatalog::parseStates). `q` matches the title and the parties' names
 * and addresses as a plain substring.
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
        ];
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

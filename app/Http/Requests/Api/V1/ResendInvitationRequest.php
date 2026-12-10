<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

/**
 * `POST /api/v1/envelopes/{envelope}/recipients/{recipient}/resend`.
 *
 * `{recipient}` is the recipient's own public id (`recipients[].id` on the envelope), not the
 * schema recipient id: a resend is about one person who was invited, and that id names them.
 * No body; the invitation is sent in this service's own words.
 */
class ResendInvitationRequest extends EnvelopeRequest
{
    public function recipientId(): string
    {
        return $this->routeValue('recipient');
    }
}

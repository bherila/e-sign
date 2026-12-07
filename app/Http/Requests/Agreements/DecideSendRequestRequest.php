<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Domain\Integration\SendRequests\SendRequest;
use App\Domain\Integration\SendRequests\SendRequests;

/**
 * Declining an agent's send request (issue #252), with an optional reason the agent can read.
 *
 * The request is looked up inside the envelope, itself inside the workspace, so another
 * envelope's request is a 404. Who may decide it is {@see SendRequests::maySee()}: the person the
 * agent acts for, and owners and administrators; anyone else is refused.
 */
class DecideSendRequestRequest extends AgreementRequest
{
    private ?SendRequest $resolvedSendRequest = null;

    public function authorize(): bool
    {
        return parent::authorize()
            && app(SendRequests::class)->maySee($this->sendRequest(), $this->currentUser(), $this->workspace());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['sometimes', 'nullable', 'string', 'max:'.SendRequest::MAX_DECLINE_REASON_LENGTH],
        ];
    }

    public function sendRequest(): SendRequest
    {
        return $this->resolvedSendRequest ??= SendRequest::query()
            ->where('envelope_id', $this->envelope()->getKey())
            ->where('public_id', $this->routeString('sendRequest'))
            ->firstOrFail();
    }

    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) && trim($reason) !== '' ? trim($reason) : null;
    }
}

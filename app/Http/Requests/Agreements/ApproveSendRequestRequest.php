<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Domain\Integration\SendRequests\SendRequests;

/**
 * Approving an agent's send request (issue #252): the envelope is sent as the approver, who must
 * be someone who sees the request and may send envelopes in the workspace
 * ({@see SendRequests::mayApprove()}).
 *
 * `digest` is the `sha256` of the digest the approver's page showed. The service refuses the
 * approval as stale (`409`, `details.reason` `stale_digest`) unless the draft still matches it, so
 * a person never approves something other than what they read.
 */
class ApproveSendRequestRequest extends DecideSendRequestRequest
{
    public function authorize(): bool
    {
        return parent::authorize()
            && app(SendRequests::class)->mayApprove($this->sendRequest(), $this->currentUser(), $this->workspace());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'digest' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
        ];
    }

    public function digest(): string
    {
        return (string) $this->validated('digest');
    }
}

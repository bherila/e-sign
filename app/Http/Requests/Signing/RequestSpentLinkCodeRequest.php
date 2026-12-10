<?php

declare(strict_types=1);

namespace App\Http\Requests\Signing;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /sign/{envelope}/{token}/code — "Send me a code" on a refused invitation link.
 *
 * Nothing in the body: the token is the route parameter and, as for the Continue button
 * ({@see StartSigningSessionRequest}), is deliberately not validated here. Whether it is a
 * spent link that may re-verify is decided later and out of band, and the answer is the same
 * neutral page whatever it was. A validation rule would be the one place that could tell
 * tokens apart.
 */
class RequestSpentLinkCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        // A guest has no user to ask a policy about; the link and the mailbox are the check.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}

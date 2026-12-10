<?php

declare(strict_types=1);

namespace App\Http\Requests\Signing;

use App\Domain\Signing\Sessions\OtpChallenges;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /sign/{envelope}/{token}/code/verify — the code mailed after "Send me a code".
 *
 * The code's shape is checked only loosely, as on the compatibility resolver: anything of a
 * plausible length reaches {@see OtpChallenges::verify()}, which counts the attempt. Refusing
 * a malformed code here without counting it would be a free probe.
 */
class VerifySpentLinkCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:16'],
        ];
    }

    public function code(): string
    {
        return $this->string('code')->trim()->value();
    }
}

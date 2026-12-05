<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Contracts\Terms\TermsRecorder;

/**
 * `POST /api/v1/contracts/{contract}/instruments/{instrument}/terms` — record terms on one
 * instrument.
 *
 * `terms` is an object of the fields to set, each a value or null; fields left out are left
 * alone. Each value is checked by the domain (`TermField::normalise`), and the result as a whole
 * by `TermsRecorder`, which answers `422 validation_failed` with every problem under
 * `details.fields["terms.<field>"]`. `note` is the reason, kept with every entry and in the audit
 * event.
 */
class SetContractTermsRequest extends ApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'terms' => ['required', 'array', 'min:1', 'max:16'],
            'note' => ['required', 'string', 'max:'.TermsRecorder::MAX_NOTE_LENGTH],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function terms(): array
    {
        $terms = $this->validated('terms');

        return is_array($terms) ? $terms : [];
    }

    public function note(): string
    {
        return (string) $this->validated('note');
    }

    public function contractId(): string
    {
        return $this->routeValue('contract');
    }

    public function instrumentId(): string
    {
        return $this->routeValue('instrument');
    }
}

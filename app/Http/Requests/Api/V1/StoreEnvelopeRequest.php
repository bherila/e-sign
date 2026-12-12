<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Domain\Evidence\Sealing\AssuranceLevel;
use App\Domain\Integration\Native\NewEnvelope;
use App\Domain\Preparation\Documents\DocumentSet;
use App\Domain\Signing\Capture\ConsentPolicy;
use App\Domain\Signing\Envelopes\SigningMode;
use App\Http\Requests\Api\V1\Concerns\SendsAgainstContract;
use App\Http\Requests\BoundsSigningCollections;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * `POST /api/v1/envelopes`.
 *
 * Two sources, exactly one of them: a published `template_version_id`, or a `document_id`
 * with the `field_schema` to place on it. They are mutually required and mutually exclusive
 * rather than "template wins if both are given", because a caller that sent both has a bug
 * and silently picking one hides it behind an envelope that is subtly not what was asked for.
 *
 * The field schema is not validated in detail here. Its rules are large, versioned, and
 * already implemented by App\Domain\Preparation\Schema\FieldSchemaDocument, which the
 * snapshot re-runs on the way in; duplicating a subset of them in a Form Request would give
 * two answers to "is this schema valid" and one of them would go stale.
 *
 * `assurance_level` and `signing_mode` are validated against their enums so an unrecognised
 * value is a 422 naming the alternatives, never a silent downgrade to the default
 * (docs/HANDOFF.md section 9: a requested assurance level that cannot be met is an error).
 */
class StoreEnvelopeRequest extends ApiRequest
{
    use BoundsSigningCollections;
    use SendsAgainstContract;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'template_version_id' => ['nullable', 'string', 'max:64'],
            'document_id' => ['nullable', 'string', 'max:64'],
            // A document set (issue #163): the documents in order. Pages in `field_schema` count
            // across the whole set (docs/preparation/document-sets.md).
            'document_ids' => ['sometimes', 'array', 'min:2', 'max:'.DocumentSet::MAX_DOCUMENTS],
            'document_ids.*' => ['required', 'string', 'max:64', 'distinct'],
            'field_schema' => ['nullable', 'array'],

            'title' => ['nullable', 'string', 'max:255'],
            // Recorded from the release, never chosen ({@see ConsentPolicy::VERSION}).
            'consent_policy_version' => ['sometimes', 'nullable', 'string', Rule::in([ConsentPolicy::VERSION])],
            'assurance_level' => ['nullable', Rule::in(array_column(AssuranceLevel::cases(), 'value'))],
            'signing_mode' => ['nullable', Rule::in(SigningMode::values())],

            // Null is accepted and means "never expires", which is different from omitting
            // the key (which takes the seven-day default).
            'expires_in_hours' => ['nullable', 'integer', 'min:1', 'max:87600'],

            // The signer's Decline and Finish later buttons (issue #165). Null means the
            // workspace decides; omitting the key copies the template's value.
            'allow_decline' => ['sometimes', 'nullable', 'boolean'],
            'show_save_for_later' => ['sometimes', 'nullable', 'boolean'],

            'recipients' => ['sometimes', 'array'],
            'recipients.*.id' => ['required', 'string', 'max:128'],
            'recipients.*.name' => ['nullable', 'string', 'max:255'],
            'recipients.*.email' => ['nullable', 'string', 'email', 'max:255'],

            'values' => ['sometimes', 'array'],
        ] + $this->contractRules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'consent_policy_version.in' => 'The consent policy version is recorded from the notice this release shows ('
                .ConsentPolicy::VERSION.'), not chosen. Leave it out.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $fromTemplate = $this->filled('template_version_id');
            $fromSet = $this->filled('document_ids');
            $fromDocument = $this->filled('document_id') || $fromSet;

            if ($fromTemplate === $fromDocument || ($fromSet && $this->filled('document_id'))) {
                $validator->errors()->add(
                    'template_version_id',
                    'Provide exactly one of template_version_id, document_id or document_ids.',
                );
            }

            if ($fromDocument && ! is_array($this->input('field_schema'))) {
                $validator->errors()->add(
                    'field_schema',
                    'An envelope built from a document needs the field_schema to place on it.',
                );
            }

            if ($fromTemplate && $this->has('field_schema')) {
                $validator->errors()->add(
                    'field_schema',
                    'A template version already carries its field schema; sending another one would be ignored.',
                );
            }
        });
    }

    public function envelopeInput(): NewEnvelope
    {
        return NewEnvelope::fromValidated($this->validated());
    }
}

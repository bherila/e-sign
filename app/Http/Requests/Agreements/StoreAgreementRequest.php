<?php

declare(strict_types=1);

namespace App\Http\Requests\Agreements;

use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Integration\Native\NewEnvelope;
use App\Domain\Preparation\Documents\DocumentSet;
use App\Domain\Signing\Envelopes\SigningMode;
use App\Http\Requests\BoundsSigningCollections;
use App\Http\Requests\Workspaces\WorkspaceScopedRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * POST /workspaces/{workspace}/agreements — the sender's new-agreement flow.
 *
 * The same shape as `POST /api/v1/envelopes` (exactly one source: a published template version,
 * or documents plus the field schema to place on them), plus `copies` (people to send the
 * completed agreement to, added to a template's parties), `send`, which sends the draft as
 * soon as it is created, and `contract`, which sends it against an existing contract. The field schema itself is validated where it always is, by the
 * snapshot, so there is one answer to "is this schema valid".
 */
class StoreAgreementRequest extends WorkspaceScopedRequest
{
    use BoundsSigningCollections;

    protected function permission(): WorkspacePermission
    {
        return WorkspacePermission::CreateEnvelopes;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'template_version_id' => ['nullable', 'string', 'max:64'],
            'document_id' => ['nullable', 'string', 'max:64'],
            'document_ids' => ['sometimes', 'array', 'min:2', 'max:'.DocumentSet::MAX_DOCUMENTS],
            'document_ids.*' => ['required', 'string', 'max:64', 'distinct'],
            'field_schema' => ['nullable', 'array'],

            'title' => ['required', 'string', 'min:1', 'max:255'],
            'signing_mode' => ['nullable', Rule::in(SigningMode::values())],
            'expires_in_hours' => ['present', 'nullable', 'integer', 'min:1', 'max:87600'],
            'require_otp' => ['sometimes', 'nullable', 'boolean'],
            'allow_decline' => ['sometimes', 'nullable', 'boolean'],
            'show_save_for_later' => ['sometimes', 'nullable', 'boolean'],

            'recipients' => ['sometimes', 'array'],
            'recipients.*.id' => ['required', 'string', 'max:128'],
            'recipients.*.name' => ['nullable', 'string', 'max:255'],
            'recipients.*.email' => ['nullable', 'string', 'email', 'max:255'],

            'copies' => ['sometimes', 'array', 'max:20'],
            'copies.*.name' => ['nullable', 'string', 'max:255'],
            'copies.*.email' => ['required', 'string', 'email', 'max:255'],

            'values' => ['sometimes', 'array'],
            'send' => ['sometimes', 'boolean'],
            'one_off' => ['sometimes', 'boolean'],

            // Sent against an existing contract (docs/contracts/README.md). Parsed by the
            // Contracts module, exactly as `contract` on POST /api/v1/envelopes is.
            'contract' => ['sometimes', 'nullable', 'array'],
            'contract.id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'contract.kind' => ['sometimes', 'nullable', 'string', 'max:32'],
            'contract.restates' => ['sometimes', 'nullable', 'boolean'],
            'contract.effective_date' => ['sometimes', 'nullable', 'string', 'max:10'],
        ];
    }

    /**
     * Creating an agreement is `createEnvelopes`; sending one against a contract writes to that
     * contract's history, which is `manageContracts` as well.
     */
    public function authorize(): bool
    {
        return parent::authorize()
            && (! is_array($this->input('contract')) || $this->can(WorkspacePermission::ManageContracts));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required' => 'Give the agreement a title recipients will recognise.',
            'recipients.*.email.email' => 'Enter a valid email address for every recipient.',
            'copies.*.email.required' => 'Enter an email address for everyone who gets a copy.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $fromTemplate = $this->filled('template_version_id');
            $fromSet = $this->filled('document_ids');
            $fromDocument = $this->filled('document_id') || $fromSet;

            if ($fromTemplate === $fromDocument || ($fromSet && $this->filled('document_id'))) {
                $validator->errors()->add('template_version_id', 'Choose a template, or upload the documents to send.');
            }

            if ($fromDocument && ! is_array($this->input('field_schema'))) {
                $validator->errors()->add('field_schema', 'Place the fields on the uploaded documents first.');
            }

            if ($fromTemplate && $this->has('field_schema')) {
                $validator->errors()->add('field_schema', 'A template already carries its fields.');
            }
        });
    }

    public function envelopeInput(): NewEnvelope
    {
        $validated = $this->validated();
        unset($validated['send'], $validated['one_off']);

        return NewEnvelope::fromValidated($validated);
    }

    /** The template was built by the upload flow for this agreement alone. */
    public function oneOff(): bool
    {
        return $this->boolean('one_off');
    }

    public function sendNow(): bool
    {
        return $this->boolean('send');
    }
}

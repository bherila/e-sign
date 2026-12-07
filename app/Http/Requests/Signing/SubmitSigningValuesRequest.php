<?php

declare(strict_types=1);

namespace App\Http\Requests\Signing;

use App\Domain\Preparation\Schema\FieldDefinition;
use App\Domain\Signing\Envelopes\ReviewedContent;
use App\Domain\Signing\Fields\FieldMateriality;
use App\Domain\Signing\Sessions\GuestSigningContext;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /sign/{envelope}/session/values — the recipient saves what they have filled in.
 *
 * Besides the values, a save states the review the page displayed
 * (`reviewed_material_sha256`, `reviewed_envelope_version`), exactly as the acceptance does.
 * The state machine compares them with the locked envelope and refuses a page showing
 * superseded terms as `stale_review`; see {@see ReviewedContent}.
 *
 * `clear` (optional) lists fields whose saved value is removed — how a page says "this box was
 * emptied", since `null` is not a value. The same ownership check applies to it, and a field
 * may not be both set and cleared in one save. Everything else about a clear (required, frozen,
 * read-only) is the state machine's, as it is for a value.
 *
 * What this checks about the values is *whose fields these are*, and only that. Types are normalised by
 * `FieldValueValidator` inside the state machine, and signature images are decoded and
 * re-encoded by `SignatureImage`; duplicating either here would create a second definition
 * of what a valid value is, and the two would drift.
 *
 * The ownership check is duplicated on purpose, though, and the duplication is the point.
 * `EnvelopeStateMachine::submitValues()` enforces docs/ARCHITECTURE.md invariant 1 by itself
 * and refuses a foreign field with an exception. Checking it here as well turns that
 * exception into a field-level validation message on the right input, which is what a signer
 * needs, while the domain keeps the authority. If this rule were ever deleted the request
 * would still be refused — one layer down, with a worse message.
 *
 * The context comes from the container rather than from the route, so the recipient this
 * validates against is the same row the controller acts on. Re-resolving it here from the
 * URL would open a gap between the check and the write.
 */
class SubmitSigningValuesRequest extends FormRequest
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
            // Present rather than required: clearing the last value a recipient had typed is
            // a legitimate submission, and `[]` is how a client says it.
            'values' => ['present', 'array', 'max:500'],
            // Field ids whose saved value is removed. Optional, so a page that never clears
            // anything sends exactly what it always has.
            'clear' => ['sometimes', 'array', 'list', 'max:500'],
            'clear.*' => ['required', 'string', 'distinct'],
            // What the page displayed when it saved: the pair the acceptance quotes, checked by
            // the state machine against the locked envelope before anything is written. A page
            // that sends neither is refused rather than trusted to be current.
            'reviewed_material_sha256' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'reviewed_envelope_version' => ['required', 'integer', 'min:1'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $context = app(GuestSigningContext::class);
            $writable = $this->writableFieldIds($context);

            /** @var array<string, mixed> $values */
            $values = $this->input('values', []);

            foreach (array_keys($values) as $fieldId) {
                if (! in_array((string) $fieldId, $writable, true)) {
                    // Same message for "no such field" and "somebody else's field". A
                    // signer has no use for the difference and a prober would.
                    $validator->errors()->add(
                        'values.'.$fieldId,
                        'This is not a field you can complete on this agreement.',
                    );
                }
            }

            $clear = $this->input('clear', []);

            if (! is_array($clear)) {
                return;
            }

            foreach ($clear as $index => $fieldId) {
                if (! is_string($fieldId)) {
                    continue;
                }

                if (! in_array($fieldId, $writable, true)) {
                    $validator->errors()->add(
                        'clear.'.$index,
                        'This is not a field you can complete on this agreement.',
                    );
                } elseif (array_key_exists($fieldId, $values)) {
                    $validator->errors()->add(
                        'clear.'.$index,
                        'A field cannot be given a value and cleared in the same save.',
                    );
                }
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function values(): array
    {
        /** @var array<string, mixed> $values */
        $values = $this->validated()['values'] ?? [];

        return $values;
    }

    /**
     * @return list<string>
     */
    public function clear(): array
    {
        /** @var list<string> $clear */
        $clear = $this->validated()['clear'] ?? [];

        return array_values($clear);
    }

    public function reviewed(): ReviewedContent
    {
        return new ReviewedContent(
            materialValuesSha256: (string) $this->validated('reviewed_material_sha256'),
            envelopeVersion: (int) $this->validated('reviewed_envelope_version'),
        );
    }

    /**
     * Fields this recipient may write: theirs, not read-only, not service-supplied.
     *
     * `signing_date` is the service-supplied one, and it is excluded because its value is
     * the recipient's own `recipient_attestations.accepted_at` — derived from an immutable
     * attestation rather than typed into a mutable table where the two could disagree
     * (docs/signing/state-machine.md).
     *
     * @return list<string>
     */
    private function writableFieldIds(GuestSigningContext $context): array
    {
        $fields = $context->envelope->fieldSchema()->fieldsFor($context->recipient->schema_recipient_id);

        return array_values(array_map(
            static fn (FieldDefinition $field): string => $field->id,
            array_filter(
                $fields,
                static fn (FieldDefinition $field): bool => ! $field->readOnly
                    && ! FieldMateriality::isServiceSupplied($field->type),
            ),
        ));
    }
}

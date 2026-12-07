<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use App\Domain\Preparation\Schema\FieldDefinition;
use App\Domain\Preparation\Schema\FieldSchemaDocument;
use App\Domain\Preparation\Schema\FieldType;
use App\Domain\Signing\Fields\FieldMateriality;

/**
 * The fields a sender fills in before sending, for a caller that will create an envelope from a
 * template version: each one's id (the key in `values` on `POST /envelopes` and
 * `PATCH /envelopes/{envelope}`), what it is called, its type, whose it is, and whether it is
 * required.
 *
 * The same rule as the sender's compose page (resources/js/agreements/compose.ts,
 * `senderFields`), which mirrors the send gate (EnvelopeStateMachine, `assertSendable`):
 *
 * - a **read-only** field of a type a sender may write, because nobody else can complete it;
 * - a **material** field (text, checkbox, agreement date) owned by a recipient who acts only
 *   after the agreement's content is frozen — a later stage, a second party in a shared first
 *   stage, or anyone at all in parallel mode, where content freezes at send. The send gate
 *   refuses such a field empty when it is required
 *   (`required_material_field_unfillable`), so a caller is told up front.
 *
 * Signature marks are a recipient's own, and the signing and approval dates are supplied by the
 * service; neither is ever listed. The sender may still prefill other fields a recipient would
 * otherwise complete; this lists what the sender has to.
 */
final class SenderFields
{
    /** Read-only field types a sender may write (EnvelopeStateMachine::setSenderValues()). */
    private const WRITABLE = [
        FieldType::Text,
        FieldType::Name,
        FieldType::Company,
        FieldType::Title,
        FieldType::AgreementDate,
        FieldType::Checkbox,
    ];

    /**
     * @return list<FieldDefinition>
     */
    public static function of(FieldSchemaDocument $schema, bool $freezesAtSend = false): array
    {
        $sharedFirstStage = count($schema->signingOrder[0] ?? []) > 1;

        return array_values(array_filter($schema->fields, static function (FieldDefinition $field) use ($schema, $freezesAtSend, $sharedFirstStage): bool {
            if ($field->readOnly) {
                return in_array($field->type, self::WRITABLE, true);
            }

            if (FieldMateriality::isServiceSupplied($field->type) || $field->type->capturesMark() || ! FieldMateriality::isMaterial($field->type)) {
                return false;
            }

            // A recipient outside the order (a cc) counts as the first stage, as on the compose page.
            return $freezesAtSend || $sharedFirstStage || ($schema->stageOf($field->recipientId) ?? 1) > 1;
        }));
    }

    /**
     * As the native API presents them.
     *
     * @return list<array{id: string, label: string|null, alias: string|null, type: string, recipient_id: string, required: bool, read_only: bool}>
     */
    public static function describe(FieldSchemaDocument $schema, bool $freezesAtSend = false): array
    {
        return array_map(static fn (FieldDefinition $field): array => [
            'id' => $field->id,
            'label' => $field->label,
            'alias' => $field->alias,
            'type' => $field->type->value,
            'recipient_id' => $field->recipientId,
            'required' => $field->required,
            'read_only' => $field->readOnly,
        ], self::of($schema, $freezesAtSend));
    }
}

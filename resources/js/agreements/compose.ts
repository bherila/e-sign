import type { Party } from '@/parties/parties';
import type { FieldDefinition, FieldSchemaDocument, FieldType } from '@/schema/fieldSchema';

/**
 * The fields the sender fills in before sending.
 *
 * - **Read-only fields** of a type a sender may write: nobody else can complete them.
 * - **Material fields** (text, checkbox, agreement date) owned by someone who acts only after
 *   the agreement text is frozen. Content freezes at the first acceptance, so in sequential
 *   order a later step's party, or a second party in a shared first step, could never fill
 *   them; the send gate refuses them empty (`required_material_field_unfillable`), and this
 *   mirrors that rule so the sender is asked up front.
 *
 * Signature marks are a recipient's own, and the signing and approval dates are supplied by the
 * service; neither is ever offered (EnvelopeStateMachine::setSenderValues).
 */
const SENDER_TYPES: FieldType[] = ['text', 'name', 'company', 'title', 'agreement_date', 'checkbox'];

const MATERIAL_TYPES: FieldType[] = ['text', 'checkbox', 'agreement_date'];

export function senderFields(schema: Pick<FieldSchemaDocument, 'fields' | 'signing_order'>): FieldDefinition[] {
  const stageOf = new Map<string, number>();
  schema.signing_order.forEach((stage, index) => stage.forEach((id) => stageOf.set(id, index + 1)));
  const sharedFirstStep = (schema.signing_order[0]?.length ?? 0) > 1;

  return schema.fields.filter((field) => {
    if (field.read_only === true) {
      return SENDER_TYPES.includes(field.type);
    }

    const ownerActsAfterFreeze = sharedFirstStep || (stageOf.get(field.recipient_id) ?? 1) > 1;

    return MATERIAL_TYPES.includes(field.type) && ownerActsAfterFreeze;
  });
}

export type SenderValue = string | boolean;

/** Required sender fields still empty, by label, for the review step. */
export function missingSenderValues(fields: FieldDefinition[], values: Record<string, SenderValue>): string[] {
  return fields
    .filter((field) => field.required !== false)
    .filter((field) => {
      const value = values[field.id];
      return field.type === 'checkbox' ? value !== true && value !== false : typeof value !== 'string' || value.trim() === '';
    })
    .map((field) => field.label ?? field.alias ?? field.id);
}

/** Only the values the sender actually entered, in the shape the service validates. */
export function valuesPayload(fields: FieldDefinition[], values: Record<string, SenderValue>): Record<string, SenderValue> {
  const out: Record<string, SenderValue> = {};

  for (const field of fields) {
    const value = values[field.id];

    if (field.type === 'checkbox') {
      if (typeof value === 'boolean') out[field.id] = value;
    } else if (typeof value === 'string' && value.trim() !== '') {
      out[field.id] = value.trim();
    }
  }

  return out;
}

export type Tristate = 'inherit' | 'yes' | 'no';

export function tristateValue(value: Tristate): boolean | null {
  return value === 'inherit' ? null : value === 'yes';
}

/**
 * The request body for a template-based agreement: contacts for the template's own parties
 * (by schema id), and anybody the sender added to copy.
 */
export function templateRecipientsPayload(
  parties: Party[],
  templateIds: ReadonlySet<string>,
): { recipients: { id: string; name: string; email: string }[]; copies: { name: string; email: string }[] } {
  return {
    recipients: parties
      .filter((party) => templateIds.has(party.id))
      .map((party) => ({ id: party.id, name: party.name.trim(), email: party.email.trim() })),
    copies: parties
      .filter((party) => !templateIds.has(party.id) && party.designation === 'cc')
      .map((party) => ({ name: party.name.trim(), email: party.email.trim() })),
  };
}

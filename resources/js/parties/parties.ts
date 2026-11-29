/**
 * The parties to an agreement, as a sender edits them: who they are, what they do, and in
 * which step they act. Translated to and from the native field schema's `recipients` and
 * `signing_order` (docs/preparation/field-schema.md), which is the only place the order lives.
 *
 * Steps are numbers a person chooses. Parties sharing a number act at the same time; higher
 * numbers act later. Gaps are closed when the schema is written, so steps 1, 3, 3 become
 * `[[a], [b, c]]`. A cc party has no step: it never appears in `signing_order`.
 */

import {
  FIELD_SCHEMA_VERSION,
  type FieldSchemaDocument,
  NATIVE_COORDINATE_SPACE,
  type Recipient,
  type RecipientDesignation,
} from '@/schema/fieldSchema';

export interface Party {
  /** The schema recipient id: the handle fields use to find their owner. Never shown as a name. */
  id: string;
  /** "Buyer", "Seller", "Witness": a display label, never an application role. */
  role: string;
  designation: RecipientDesignation;
  /** 1-based; ignored for cc. */
  step: number;
  name: string;
  email: string;
}

/** Placeholder contact details a template carries until a sender fills them in. */
export const PLACEHOLDER_DOMAIN = 'placeholder.invalid';

export function isPlaceholderEmail(email: string | null | undefined): boolean {
  return typeof email === 'string' && email.toLowerCase().endsWith(`@${PLACEHOLDER_DOMAIN}`);
}

export const DESIGNATION_OPTIONS: { value: RecipientDesignation; label: string; hint: string }[] = [
  { value: 'signer', label: 'Signer', hint: 'Signs the agreement' },
  { value: 'approver', label: 'Approver', hint: 'Approves it in their step, without signing' },
  { value: 'cc', label: 'Gets a copy', hint: 'Receives the completed copy only' },
];

/** A schema identifier from a label: lowercase letters, digits and underscores, unique among `taken`. */
export function partyIdFrom(label: string, taken: Iterable<string>): string {
  const base =
    label
      .toLowerCase()
      .normalize('NFKD')
      .replace(/[^a-z0-9]+/g, '_')
      .replace(/^_+|_+$/g, '')
      .slice(0, 40) || 'party';
  const used = new Set(taken);
  const start = /^[a-z0-9]/.test(base) ? base : `p_${base}`;
  let candidate = start;
  let n = 2;

  while (used.has(candidate)) {
    candidate = `${start}_${n}`;
    n += 1;
  }

  return candidate;
}

export function newParty(existing: Party[], designation: RecipientDesignation = 'signer'): Party {
  const label =
    designation === 'cc'
      ? `Copy ${existing.filter((party) => party.designation === 'cc').length + 1}`
      : designation === 'approver'
        ? `Approver ${existing.filter((party) => party.designation === 'approver').length + 1}`
        : `Signer ${existing.filter((party) => party.designation === 'signer').length + 1}`;
  const acting = existing.filter((party) => party.designation !== 'cc');
  const lastStep = acting.reduce((max, party) => Math.max(max, party.step), 0);

  return {
    id: partyIdFrom(label, existing.map((party) => party.id)),
    role: label,
    designation,
    step: designation === 'cc' ? 0 : lastStep + 1,
    name: '',
    email: '',
  };
}

/**
 * The steps actually used, renumbered from 1 in order, so the schema never carries an empty stage.
 */
export function signingOrderOf(parties: Party[]): string[][] {
  const acting = parties.filter((party) => party.designation !== 'cc');
  const steps = [...new Set(acting.map((party) => Math.max(1, Math.floor(party.step || 1))))].sort((a, b) => a - b);

  return steps.map((step) =>
    acting.filter((party) => Math.max(1, Math.floor(party.step || 1)) === step).map((party) => party.id),
  );
}

/**
 * Schema recipients for these parties. A party without contact details gets a placeholder that
 * can never be delivered to (`.invalid`), so a template never carries somebody's real address by
 * accident and an envelope cannot be sent to a placeholder: the sender is asked for the real one.
 */
export function recipientsOf(parties: Party[]): Recipient[] {
  return parties.map((party) => {
    const role = party.role.trim() || party.id;
    const recipient: Recipient = {
      id: party.id,
      name: party.name.trim() || role,
      email: party.email.trim() || `${party.id.replace(/_/g, '-')}@${PLACEHOLDER_DOMAIN}`,
      role,
    };

    if (party.designation !== 'signer') {
      recipient.designation = party.designation;
    }

    return recipient;
  });
}

/** Read the parties back out of a schema document, steps from `signing_order`. */
export function partiesOf(document: Pick<FieldSchemaDocument, 'recipients' | 'signing_order'>): Party[] {
  const stepOf = new Map<string, number>();

  document.signing_order.forEach((stage, index) => {
    for (const id of stage) stepOf.set(id, index + 1);
  });

  return document.recipients.map((recipient) => ({
    id: recipient.id,
    role: recipient.role ?? recipient.name ?? recipient.id,
    designation: recipient.designation ?? 'signer',
    step: recipient.designation === 'cc' ? 0 : (stepOf.get(recipient.id) ?? 1),
    name: isPlaceholderEmail(recipient.email) ? '' : (recipient.name ?? ''),
    email: isPlaceholderEmail(recipient.email) ? '' : (recipient.email ?? ''),
  }));
}

/** A field-less starting schema for a document: valid as a draft, refused at send until fields exist. */
export function starterSchema(documentId: string, parties: Party[]): FieldSchemaDocument {
  return {
    schema_version: FIELD_SCHEMA_VERSION,
    document_id: documentId,
    coordinate_space: { ...NATIVE_COORDINATE_SPACE },
    recipients: recipientsOf(parties),
    signing_order: signingOrderOf(parties),
    fields: [],
  } as FieldSchemaDocument;
}

/** Replace a schema's parties, keeping its fields. */
export function withParties<T extends Pick<FieldSchemaDocument, 'recipients' | 'signing_order' | 'schema_version'>>(
  document: T,
  parties: Party[],
): T {
  return {
    ...document,
    // Designations need 1.2; lifting an older document is safe because every later version keeps
    // every earlier one's meaning (docs/preparation/field-schema.md, versioning).
    schema_version: parties.some((party) => party.designation !== 'signer') ? FIELD_SCHEMA_VERSION : document.schema_version,
    recipients: recipientsOf(parties),
    signing_order: signingOrderOf(parties),
  };
}

/** Problems a person can fix before anything is sent to the server. */
export function partyProblems(parties: Party[], options: { requireContacts: boolean }): string[] {
  const problems: string[] = [];

  if (!parties.some((party) => party.designation === 'signer')) {
    problems.push('Add at least one signer.');
  }

  const roles = new Map<string, number>();
  for (const party of parties) {
    const key = party.role.trim().toLowerCase();
    if (key === '') problems.push('Give every party a role, such as “Buyer” or “Witness”.');
    roles.set(key, (roles.get(key) ?? 0) + 1);
  }

  for (const [role, count] of roles) {
    if (role !== '' && count > 1) problems.push(`Two parties are called “${role}”. Give each a different role.`);
  }

  if (options.requireContacts) {
    for (const party of parties) {
      const label = party.role.trim() || 'A party';

      if (party.name.trim() === '' && party.designation !== 'cc') problems.push(`${label} needs a name.`);
      if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(party.email.trim())) problems.push(`${label} needs an email address.`);
      else if (isPlaceholderEmail(party.email)) problems.push(`${label} needs a real email address.`);
    }
  }

  return [...new Set(problems)];
}

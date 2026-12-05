/**
 * The contract shapes the contracts pages read. They are the native API's own resources
 * (ContractResource, ContractInstrumentResource), so a field here means what
 * docs/api/native-v1.md says it means.
 */

/** Only `active` exists today; terms add the rest. Unknown values are shown as they are. */
export type ContractStatus = 'active' | (string & {});

export type InstrumentKind =
  | 'original'
  | 'amendment'
  | 'renewal'
  | 'termination'
  | 'non_renewal_notice'
  | 'notice'
  | 'other';

export type InstrumentSource = 'envelope' | 'imported';

export interface Counterparty {
  name: string | null;
  email: string | null;
}

export interface ContractFlag {
  flag: string;
  reason: string | null;
  raised_at: string | null;
}

export interface ContractInstrument {
  id: string;
  sequence: number;
  kind: InstrumentKind;
  restates: boolean;
  source: InstrumentSource;
  envelope_id: string | null;
  executed_at: string | null;
  effective_at: string | null;
  attached_at: string;
  attached_by: { type: string; label: string | null };
}

export interface ContractSummary {
  id: string;
  title: string;
  reference: string | null;
  status: ContractStatus;
  counterparties: Counterparty[];
  flags: ContractFlag[];
  ended_at: string | null;
  legal_hold: boolean;
  created_at: string | null;
  updated_at: string | null;
  instrument_count: number;
}

export interface ContractDetail extends ContractSummary {
  instruments: ContractInstrument[];
}

const STATUS_LABELS: Record<string, string> = {
  active: 'Active',
};

export function statusLabel(status: string): string {
  return STATUS_LABELS[status] ?? status;
}

const KIND_LABELS: Record<InstrumentKind, string> = {
  original: 'Original',
  amendment: 'Amendment',
  renewal: 'Renewal',
  termination: 'Termination',
  non_renewal_notice: 'Non-renewal notice',
  notice: 'Notice',
  other: 'Other',
};

export function kindLabel(kind: string): string {
  return (KIND_LABELS as Record<string, string>)[kind] ?? kind;
}

const FLAG_LABELS: Record<string, string> = {
  original_not_on_file: 'Original not on file',
  history_needs_review: 'History needs review',
};

export function flagLabel(flag: string): string {
  return FLAG_LABELS[flag] ?? flag;
}

/** "Name <email>", or whichever half is present. */
export function counterpartyLabel(party: Counterparty): string {
  const name = party.name?.trim() ?? '';
  const email = party.email?.trim() ?? '';

  if (name !== '' && email !== '') return `${name} (${email})`;

  return name || email || 'Unnamed party';
}

/** One line naming who a contract is with. */
export function counterpartiesSummary(parties: Counterparty[]): string {
  if (parties.length === 0) return 'No counterparties recorded';

  const names = parties.map((party) => party.name?.trim() || party.email?.trim() || 'Unnamed party');

  return names.length <= 3 ? names.join(', ') : `${names.slice(0, 3).join(', ')} and ${names.length - 3} more`;
}

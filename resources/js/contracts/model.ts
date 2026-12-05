/**
 * The contract shapes the contracts pages read. They are the native API's own resources
 * (ContractResource, ContractInstrumentResource), so a field here means what
 * docs/api/native-v1.md says it means.
 */

/** Derived from terms and the date, never set. Unknown values are shown as they are. */
export type ContractStatus =
  | 'pending'
  | 'active'
  | 'expiring'
  | 'expired'
  | 'terminated'
  | 'superseded'
  | (string & {});

export type TermFieldName =
  | 'effective_date'
  | 'term_end'
  | 'auto_renew'
  | 'renewal_term_months'
  | 'notice_period_days'
  | 'termination_effective_date';

export const TERM_FIELDS: TermFieldName[] = [
  'effective_date',
  'term_end',
  'auto_renew',
  'renewal_term_months',
  'notice_period_days',
  'termination_effective_date',
];

/** A term's value as the API presents it: a `YYYY-MM-DD` date, a boolean, a count, or null. */
export type TermValue = string | boolean | number | null;

export interface EffectiveTerm {
  value: TermValue;
  /** The instrument that set it, or null when none has. */
  instrument_id: string | null;
}

export interface TermEntry {
  id: string;
  change_id: string;
  instrument_id: string | null;
  instrument_kind: string | null;
  instrument_sequence: number | null;
  field: string;
  value: TermValue;
  note: string | null;
  set_at: string;
  set_by: { type: string; label: string | null };
}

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
  /** On the detail: the terms this instrument carries (its latest entry per field). */
  terms?: Partial<Record<TermFieldName, TermValue>>;
}

export interface ContractSummary {
  id: string;
  title: string;
  reference: string | null;
  status: ContractStatus;
  counterparties: Counterparty[];
  flags: ContractFlag[];
  effective_date?: string | null;
  current_term_end?: string | null;
  notice_deadline?: string | null;
  terminates_on?: string | null;
  ends_on?: string | null;
  ended_at: string | null;
  legal_hold: boolean;
  created_at: string | null;
  updated_at: string | null;
  instrument_count: number;
}

export interface ContractDetail extends ContractSummary {
  instruments: ContractInstrument[];
  terms?: Record<TermFieldName, EffectiveTerm>;
  term_history?: TermEntry[];
}

const STATUS_LABELS: Record<string, string> = {
  pending: 'Pending',
  active: 'Active',
  expiring: 'Expiring',
  expired: 'Expired',
  terminated: 'Terminated',
  superseded: 'Superseded',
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

const TERM_LABELS: Record<TermFieldName, string> = {
  effective_date: 'Effective date',
  term_end: 'Term end',
  auto_renew: 'Auto-renew',
  renewal_term_months: 'Renewal term',
  notice_period_days: 'Notice period',
  termination_effective_date: 'Termination effective',
};

export function termLabel(field: string): string {
  return (TERM_LABELS as Record<string, string>)[field] ?? field;
}

/**
 * A calendar date (`YYYY-MM-DD`) for people. Read and shown in UTC so the day never moves with
 * the viewer's zone: a term that ends on 31 December says 31 December everywhere.
 */
export function formatCalendarDate(value: string | null | undefined): string {
  if (!value) return '';

  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);

  if (!match) return value;

  const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])));

  return date.toLocaleDateString(undefined, { dateStyle: 'medium', timeZone: 'UTC' });
}

/** One term's value in words. */
export function formatTermValue(field: string, value: TermValue | undefined): string {
  if (value === undefined) return 'Not set';

  switch (field) {
    case 'term_end':
      return value === null ? 'No fixed end' : formatCalendarDate(String(value));
    case 'effective_date':
    case 'termination_effective_date':
      return value === null ? 'None' : formatCalendarDate(String(value));
    case 'auto_renew':
      return value === null ? 'Not set' : value ? 'Yes' : 'No';
    case 'renewal_term_months':
      return value === null ? 'None' : value === 1 ? '1 month' : `${String(value)} months`;
    case 'notice_period_days':
      return value === null ? 'None' : value === 1 ? '1 day' : `${String(value)} days`;
    default:
      return value === null ? 'None' : String(value);
  }
}

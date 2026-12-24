/**
 * The envelope shapes the sender pages read. They are the native API's own resources
 * (EnvelopeSummaryResource, EnvelopeResource, RecipientResource), served to the signed-in
 * pages by the same domain services, so a field here means what docs/api/native-v1.md says it
 * means.
 */

export type EnvelopeState =
  | 'draft'
  | 'sent'
  | 'in_progress'
  | 'finalizing'
  | 'completed'
  | 'cancelled'
  | 'declined'
  | 'expired'
  | 'finalization_failed';

export type RecipientState = 'pending' | 'active' | 'signed' | 'declined' | 'copied';

export type Designation = 'signer' | 'approver' | 'cc';

export interface Recipient {
  id: string;
  schema_recipient_id: string;
  name: string | null;
  email: string | null;
  designation: Designation;
  order_index: number;
  state: RecipientState;
  signed_at: string | null;
  declined_at: string | null;
  decline_reason: string | null;
  invited_at: string | null;
  last_reminded_at: string | null;
}

export interface EnvelopeSummary {
  id: string;
  title: string;
  state: EnvelopeState;
  signing_mode: 'sequential' | 'parallel';
  source_template_version_id: string | null;
  created_at: string | null;
  sent_at: string | null;
  expires_at: string | null;
  completed_at: string | null;
  cancelled_at: string | null;
  declined_at: string | null;
  expired_at: string | null;
  recipients: Recipient[];
}

export interface Page<T> {
  data: T[];
  meta: { next_cursor: string | null };
}

export const STATE_LABELS: Record<EnvelopeState, string> = {
  draft: 'Draft',
  sent: 'Out for signature',
  in_progress: 'Out for signature',
  finalizing: 'Finishing',
  completed: 'Completed',
  cancelled: 'Cancelled',
  declined: 'Declined',
  expired: 'Expired',
  finalization_failed: 'Needs attention',
};

export type StateTone = 'neutral' | 'progress' | 'success' | 'danger' | 'muted';

export const STATE_TONES: Record<EnvelopeState, StateTone> = {
  draft: 'neutral',
  sent: 'progress',
  in_progress: 'progress',
  finalizing: 'progress',
  completed: 'success',
  cancelled: 'muted',
  declined: 'danger',
  expired: 'danger',
  finalization_failed: 'danger',
};

export function stateLabel(state: string): string {
  return (STATE_LABELS as Record<string, string>)[state] ?? state;
}

export function stateTone(state: string): StateTone {
  return (STATE_TONES as Record<string, StateTone>)[state] ?? 'neutral';
}

/** The list's filter chips, each a set of states the server filters on. */
export interface AgreementFilter {
  key: string;
  label: string;
  states: EnvelopeState[];
}

export const AGREEMENT_FILTERS: AgreementFilter[] = [
  { key: 'all', label: 'All', states: [] },
  { key: 'attention', label: 'Needs attention', states: ['declined', 'expired', 'finalization_failed'] },
  { key: 'out', label: 'Out for signature', states: ['sent', 'in_progress', 'finalizing'] },
  { key: 'drafts', label: 'Drafts', states: ['draft'] },
  { key: 'completed', label: 'Completed', states: ['completed'] },
  { key: 'closed', label: 'Closed', states: ['cancelled', 'declined', 'expired'] },
];

export function displayName(recipient: Pick<Recipient, 'name' | 'email'>): string {
  const name = recipient.name?.trim();

  return name ? name : recipient.email?.trim() || 'Unnamed recipient';
}

/** Recipients who are asked to act: everyone but cc recipients. */
export function actingRecipients(recipients: Recipient[]): Recipient[] {
  return recipients.filter((recipient) => recipient.designation !== 'cc');
}

/**
 * One line answering "where is this agreement": how many have acted, and who it is waiting for.
 * Only recipients in the current stage (state `active`) are named as waited on; later stages
 * are not waited on yet.
 */
export function progressSummary(envelope: Pick<EnvelopeSummary, 'state' | 'recipients'>): string {
  const acting = actingRecipients(envelope.recipients);
  const done = acting.filter((recipient) => recipient.state === 'signed').length;
  const total = acting.length;

  switch (envelope.state) {
    case 'draft':
      return total === 1 ? '1 recipient' : `${total} recipients`;
    case 'completed':
      return `All ${total} done`;
    case 'declined': {
      const decliner = acting.find((recipient) => recipient.state === 'declined');
      return decliner ? `Declined by ${displayName(decliner)}` : 'Declined';
    }
    case 'sent':
    case 'in_progress': {
      const waiting = acting.filter((recipient) => recipient.state === 'active').map(displayName);
      const head = `${done} of ${total} done`;

      if (waiting.length === 0) return head;
      if (waiting.length <= 2) return `${head} · waiting for ${waiting.join(' and ')}`;

      return `${head} · waiting for ${waiting[0]} and ${waiting.length - 1} others`;
    }
    default:
      return `${done} of ${total} done`;
  }
}

/** The date a row shows beside its state: when it closed if it has, when it was sent if not. */
export function keyDate(envelope: EnvelopeSummary): { label: string; iso: string } | null {
  const candidates: [string, string | null][] = [
    ['Completed', envelope.completed_at],
    ['Cancelled', envelope.cancelled_at],
    ['Declined', envelope.declined_at],
    ['Expired', envelope.expired_at],
    ['Sent', envelope.sent_at],
    ['Created', envelope.created_at],
  ];

  for (const [label, iso] of candidates) {
    if (iso) return { label, iso };
  }

  return null;
}

export function formatDate(iso: string | null | undefined, withTime = false): string {
  if (!iso) return '';

  const date = new Date(iso);

  if (Number.isNaN(date.getTime())) return iso;

  return withTime
    ? date.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
    : date.toLocaleDateString(undefined, { dateStyle: 'medium' });
}

export type MailDeliveryState =
  | 'queued'
  | 'sent_to_provider'
  | 'accepted'
  | 'delivered'
  | 'bounced'
  | 'complained'
  | 'failed'
  | 'withdrawn';

/**
 * What happened to the last signing message (invitation or reminder) a recipient was sent, as
 * RecipientDeliveryReader reports it. `bounce.message` is a receiving mail server's own words:
 * render it as text, never as markup.
 */
export interface RecipientDeliveryInfo {
  kind: 'invitation' | 'reminder' | null;
  state: MailDeliveryState | null;
  at: string | null;
  bounce: { type: 'hard' | 'soft'; sub_type: string | null; message: string | null } | null;
  needs_attention: boolean;
  /** Present when the viewer may resend an invitation to this recipient now. */
  resend_url: string | null;
}

/** One line for a recipient's last signing message, or null when there is nothing to say. */
export function deliveryLabel(delivery: Pick<RecipientDeliveryInfo, 'kind' | 'state' | 'bounce'>): string | null {
  if (!delivery.state || !delivery.kind) return null;

  const what = delivery.kind === 'reminder' ? 'Reminder' : 'Invitation';

  switch (delivery.state) {
    case 'queued':
      return `${what} waiting to send`;
    case 'sent_to_provider':
    case 'accepted':
      return `${what} sent`;
    case 'delivered':
      return `${what} delivered`;
    case 'bounced':
      return delivery.bounce?.type === 'hard'
        ? `${what} bounced: the address does not accept mail`
        : `${what} bounced`;
    case 'complained':
      return `${what} marked as spam by the recipient`;
    case 'failed':
      return `${what} could not be sent`;
    case 'withdrawn':
      return `${what} not sent: no longer needed`;
    default:
      return null;
  }
}

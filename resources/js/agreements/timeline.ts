/**
 * Turning an envelope's event feed (the native API's `/events`, the same rows webhooks carry)
 * into sentences for the agreement page's timeline.
 */

export interface EnvelopeEvent {
  id: string;
  event: string;
  occurred_at: string;
  payload: Record<string, unknown> | null;
}

const EVENT_LABELS: Record<string, string> = {
  'signing_request.created': 'Created',
  'signing_request.sent': 'Sent for signature',
  'signing_request.viewed': 'Opened',
  'signing_request.updated': 'Updated',
  'signing_request.deleted': 'Deleted',
  'signing_request.completed': 'Completed and sealed',
  'signing_request.certificate.generated': 'Completion report generated',
  'signing_request.cancelled': 'Cancelled',
  'signing_request.expired': 'Expired',
  'signing_request.reminder.sent': 'Reminder sent',
  'signing_request.recipient.signed': 'Signed',
  'signing_request.recipient.declined': 'Declined',
  'signing_request.recipient.identity_changed': 'Recipient details changed',
};

function recipientOf(payload: Record<string, unknown> | null): { name: string | null; designation: string | null } | null {
  const recipients = payload?.recipients;

  if (!Array.isArray(recipients) || recipients.length !== 1) {
    return null;
  }

  const recipient = recipients[0] as Record<string, unknown> | null;

  if (recipient === null || typeof recipient !== 'object') {
    return null;
  }

  const name = typeof recipient.name === 'string' && recipient.name.trim() !== '' ? recipient.name.trim() : null;
  const email = typeof recipient.email === 'string' && recipient.email.trim() !== '' ? recipient.email.trim() : null;

  return {
    name: name ?? email,
    designation: typeof recipient.designation === 'string' ? recipient.designation : null,
  };
}

/** One line for an event: what happened and, for a recipient event, to whom. */
export function describeEvent(event: Pick<EnvelopeEvent, 'event' | 'payload'>): string {
  const recipientScoped = event.event.startsWith('signing_request.recipient.');
  let label = EVENT_LABELS[event.event] ?? event.event;
  const recipient = recipientScoped ? recipientOf(event.payload) : null;

  if (event.event === 'signing_request.recipient.signed' && recipient?.designation === 'Approver') {
    label = 'Approved';
  }

  return recipient?.name ? `${label} — ${recipient.name}` : label;
}

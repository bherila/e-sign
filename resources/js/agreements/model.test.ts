import { deliveryLabel, type EnvelopeSummary, keyDate, progressSummary, type Recipient } from './model';

function recipient(overrides: Partial<Recipient>): Recipient {
  return {
    id: 'r',
    schema_recipient_id: 'buyer',
    name: 'Dana Buyer',
    email: 'dana@buyer.example.test',
    designation: 'signer',
    order_index: 1,
    state: 'pending',
    signed_at: null,
    declined_at: null,
    decline_reason: null,
    invited_at: null,
    last_reminded_at: null,
    ...overrides,
  };
}

function envelope(state: EnvelopeSummary['state'], recipients: Recipient[]): EnvelopeSummary {
  return {
    id: 'e',
    title: 'Synthetic NDA',
    state,
    signing_mode: 'sequential',
    source_template_version_id: null,
    created_at: '2026-11-01T10:00:00Z',
    sent_at: state === 'draft' ? null : '2026-11-02T10:00:00Z',
    expires_at: null,
    completed_at: state === 'completed' ? '2026-11-03T10:00:00Z' : null,
    cancelled_at: null,
    declined_at: null,
    expired_at: null,
    recipients,
  };
}

describe('progressSummary', () => {
  it('names only the current stage as waited on and leaves cc recipients out', () => {
    const summary = progressSummary(
      envelope('in_progress', [
        recipient({ state: 'signed', name: 'Dana Buyer' }),
        recipient({ state: 'active', name: 'Sam Seller', order_index: 2 }),
        recipient({ state: 'pending', name: 'Pat Approver', designation: 'approver', order_index: 3 }),
        recipient({ state: 'copied', name: 'Casey Copy', designation: 'cc', order_index: 0 }),
      ]),
    );

    expect(summary).toBe('1 of 3 done · waiting for Sam Seller');
  });

  it('summarises a long parallel stage', () => {
    const summary = progressSummary(
      envelope('sent', [
        recipient({ state: 'active', name: 'A' }),
        recipient({ state: 'active', name: 'B' }),
        recipient({ state: 'active', name: 'C' }),
      ]),
    );

    expect(summary).toBe('0 of 3 done · waiting for A and 2 others');
  });

  it('names who declined', () => {
    expect(progressSummary(envelope('declined', [recipient({ state: 'declined', name: null })]))).toBe(
      'Declined by dana@buyer.example.test',
    );
  });

  it('counts recipients on a draft', () => {
    expect(progressSummary(envelope('draft', [recipient({}), recipient({ designation: 'cc' })]))).toBe('1 recipient');
  });
});

describe('keyDate', () => {
  it('prefers when it closed over when it was sent', () => {
    expect(keyDate(envelope('completed', []))).toEqual({ label: 'Completed', iso: '2026-11-03T10:00:00Z' });
    expect(keyDate(envelope('sent', []))).toEqual({ label: 'Sent', iso: '2026-11-02T10:00:00Z' });
    expect(keyDate(envelope('draft', []))).toEqual({ label: 'Created', iso: '2026-11-01T10:00:00Z' });
  });
});

describe('deliveryLabel', () => {
  it('says nothing before any signing message', () => {
    expect(deliveryLabel({ kind: null, state: null, bounce: null })).toBeNull();
  });

  it('distinguishes a hard bounce from a soft one', () => {
    expect(deliveryLabel({ kind: 'invitation', state: 'bounced', bounce: { type: 'hard', sub_type: null, message: null } })).toBe(
      'Invitation bounced: the address does not accept mail',
    );
    expect(deliveryLabel({ kind: 'reminder', state: 'bounced', bounce: { type: 'soft', sub_type: null, message: null } })).toBe(
      'Reminder bounced',
    );
  });

  it('reports the honest state of a message nobody has confirmed', () => {
    expect(deliveryLabel({ kind: 'invitation', state: 'sent_to_provider', bounce: null })).toBe('Invitation sent');
    expect(deliveryLabel({ kind: 'invitation', state: 'delivered', bounce: null })).toBe('Invitation delivered');
    expect(deliveryLabel({ kind: 'reminder', state: 'withdrawn', bounce: null })).toBe('Reminder not sent: no longer needed');
    expect(deliveryLabel({ kind: 'invitation', state: 'complained', bounce: null })).toBe(
      'Invitation marked as spam by the recipient',
    );
  });
});

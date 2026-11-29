import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import AgreementDetail, { type AgreementPayload } from './AgreementDetail';

function recipient(overrides: Record<string, unknown>) {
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

function payload(overrides: Partial<AgreementPayload> = {}): AgreementPayload {
  return {
    workspace: { publicId: 'W', name: 'Synthetic Workspace' },
    envelope: {
      id: 'E',
      title: 'Synthetic NDA',
      state: 'in_progress',
      signing_mode: 'sequential',
      created_at: '2026-11-01T00:00:00Z',
      sent_at: '2026-11-02T00:00:00Z',
      completed_at: null,
      cancelled_at: null,
      declined_at: null,
      expired_at: null,
      expires_at: '2026-11-09T00:00:00Z',
      cancel_reason: null,
      finalization_failure_reason: null,
      document_sha256: 'a'.repeat(64),
      recipients: [
        recipient({ id: 'r1', state: 'signed', signed_at: '2026-11-03T00:00:00Z' }),
        recipient({ id: 'r2', schema_recipient_id: 'seller', name: 'Sam Seller', state: 'active', order_index: 2 }),
        recipient({ id: 'r3', schema_recipient_id: 'cc_1', name: 'Casey Copy', designation: 'cc', state: 'copied', order_index: 0 }),
      ] as AgreementPayload['envelope']['recipients'],
    },
    settings: {
      signingMode: 'sequential',
      expiresAt: '2026-11-09T00:00:00Z',
      expiresInHours: 168,
      requireOtp: false,
      allowDecline: true,
      showSaveForLater: true,
      fromTemplate: true,
    },
    documents: [{ position: 1, title: 'Synthetic NDA', pageCount: 2, viewUrl: '/doc/view' }],
    artifacts: [],
    permissions: { manage: true, readAudit: false },
    actions: { send: false, cancel: true, edit: false },
    urls: {
      list: '/w/agreements',
      self: '/w/agreements/E',
      send: '/w/agreements/E/send',
      cancel: '/w/agreements/E/cancel',
      events: null,
      evidenceBundle: null,
      edit: null,
    },
    ...overrides,
  };
}

describe('AgreementDetail', () => {
  it('groups recipients into steps with copies apart', () => {
    render(<AgreementDetail initial={payload()} />);

    expect(screen.getByText('Step 1')).toBeInTheDocument();
    expect(screen.getByText('Step 2')).toBeInTheDocument();
    expect(screen.getByText('Receive a copy when complete')).toBeInTheDocument();
    expect(screen.getByText('Casey Copy')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'View' })).toHaveAttribute('href', '/doc/view');
  });

  it('cancels with the reason given and shows the new state', async () => {
    const fetch = jest.fn(async () => ({
      ok: true,
      status: 200,
      text: async () =>
        JSON.stringify(
          payload({
            envelope: { ...payload().envelope, state: 'cancelled', cancel_reason: 'Superseded' },
            actions: { send: false, cancel: false, edit: false },
          }),
        ),
    }));
    globalThis.fetch = fetch as unknown as typeof globalThis.fetch;

    render(<AgreementDetail initial={payload()} />);

    fireEvent.click(screen.getByRole('button', { name: 'Cancel agreement' }));
    fireEvent.change(await screen.findByLabelText('Reason (optional)'), { target: { value: 'Superseded' } });
    const confirm = screen.getAllByRole('button', { name: 'Cancel agreement' }).at(-1);
    if (!confirm) throw new Error('no confirm button');
    fireEvent.click(confirm);

    await waitFor(() => expect(screen.getByText('Cancelled: Superseded')).toBeInTheDocument());
    expect(JSON.parse(String((fetch.mock.calls[0] as unknown[])[1] && ((fetch.mock.calls[0] as unknown[])[1] as RequestInit).body))).toEqual({
      reason: 'Superseded',
    });
  });
});

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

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
  it('shows a bounced invitation as an alert with the server\'s words as text, and resends it', async () => {
    const bounced = payload({
      deliveries: {
        r2: {
          kind: 'invitation',
          state: 'bounced',
          at: '2026-11-03T01:00:00Z',
          bounce: { type: 'hard', sub_type: null, message: '<b>550</b> user unknown' },
          needs_attention: true,
          resend_url: '/w/agreements/E/recipients/r2/resend-invitation',
        },
        r1: {
          kind: 'invitation',
          state: 'delivered',
          at: '2026-11-02T01:00:00Z',
          bounce: null,
          needs_attention: false,
          resend_url: null,
        },
      },
    });
    const fetch = jest.fn(async () => ({
      ok: true,
      status: 200,
      text: async () =>
        JSON.stringify(
          payload({
            deliveries: {
              r2: { kind: 'invitation', state: 'queued', at: null, bounce: null, needs_attention: false, resend_url: null },
            },
          }),
        ),
    }));
    globalThis.fetch = fetch as unknown as typeof globalThis.fetch;

    render(<AgreementDetail initial={bounced} />);

    expect(screen.getByTestId('undelivered-alert')).toHaveTextContent('The invitation to Sam Seller was not delivered.');
    expect(screen.getByText('Invitation bounced: the address does not accept mail', { exact: false })).toBeInTheDocument();
    expect(screen.getByText('Invitation delivered', { exact: false })).toBeInTheDocument();
    // Text, not markup.
    expect(screen.getByText('<b>550</b> user unknown')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Resend invitation' }));

    await waitFor(() =>
      expect(screen.getByText('A new invitation is on its way. The previous link no longer works.')).toBeInTheDocument(),
    );
    expect((fetch.mock.calls[0] as unknown[])[0]).toBe('/w/agreements/E/recipients/r2/resend-invitation');
    expect(screen.queryByTestId('undelivered-alert')).not.toBeInTheDocument();
    expect(screen.getByText('Invitation waiting to send', { exact: false })).toBeInTheDocument();
  });

  it('shows no alert and no resend when nothing needs attention', () => {
    render(<AgreementDetail initial={payload()} />);

    expect(screen.queryByTestId('undelivered-alert')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Resend invitation' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Correct details' })).not.toBeInTheDocument();
  });

  it('corrects a recipient address with a PATCH and says what happens to the old link', async () => {
    const fetch = jest.fn(async () => ({
      ok: true,
      status: 200,
      text: async () =>
        JSON.stringify(
          payload({
            envelope: {
              ...payload().envelope,
              recipients: [
                recipient({ id: 'r1', state: 'signed', signed_at: '2026-11-03T00:00:00Z' }),
                recipient({ id: 'r2', schema_recipient_id: 'seller', name: 'Sam Seller', email: 'sam@seller.example.test', state: 'active', order_index: 2 }),
              ] as AgreementPayload['envelope']['recipients'],
            },
            contactCorrections: { r2: '/w/agreements/E/recipients/r2/contact' },
          }),
        ),
    }));
    globalThis.fetch = fetch as unknown as typeof globalThis.fetch;

    render(<AgreementDetail initial={payload({ contactCorrections: { r2: '/w/agreements/E/recipients/r2/contact' } })} />);

    // Only the recipient the server offers it for.
    expect(screen.getAllByRole('button', { name: 'Correct details' })).toHaveLength(1);
    fireEvent.click(screen.getByRole('button', { name: 'Correct details' }));
    fireEvent.change(await screen.findByLabelText('Email'), { target: { value: 'sam@seller.example.test' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save correction' }));

    await waitFor(() =>
      expect(screen.getByText('The link sent to the old address no longer works', { exact: false })).toBeInTheDocument(),
    );
    const [url, init] = fetch.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('/w/agreements/E/recipients/r2/contact');
    expect(init.method).toBe('PATCH');
    expect(JSON.parse(init.body as string)).toEqual({ name: 'Sam Seller', email: 'sam@seller.example.test' });
    expect(screen.getByText('sam@seller.example.test')).toBeInTheDocument();
  });
  it('shows a refused correction inside the dialog and keeps it open', async () => {
    const message = 'Sam Seller has already filled in fields, so their address cannot change.';
    globalThis.fetch = jest.fn(async () => ({
      ok: false,
      status: 409,
      text: async () => JSON.stringify({ error: { code: 'conflict', message, details: { reason: 'values_submitted' } } }),
    })) as unknown as typeof globalThis.fetch;

    render(
      <AgreementDetail
        initial={payload({
          envelope: {
            ...payload().envelope,
            recipients: [
              recipient({ id: 'r2', schema_recipient_id: 'seller', name: 'Sam Seller', email: 'sam@seller.example.test', state: 'active' }),
            ] as AgreementPayload['envelope']['recipients'],
          },
          contactCorrections: { r2: '/w/agreements/E/recipients/r2/contact' },
        })}
      />,
    );

    fireEvent.click(screen.getByRole('button', { name: 'Correct details' }));
    fireEvent.change(await screen.findByLabelText('Email'), { target: { value: 'sam.fixed@seller.example.test' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save correction' }));

    const inDialog = await screen.findByTestId('correction-error');
    expect(inDialog).toHaveTextContent(message);
    expect(within(screen.getByRole('dialog')).getByTestId('correction-error')).toBe(inDialog);
    expect(screen.getByRole('button', { name: 'Save correction' })).toBeInTheDocument();
  });
});

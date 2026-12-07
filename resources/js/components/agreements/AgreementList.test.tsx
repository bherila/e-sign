import { render, screen, waitFor } from '@testing-library/react';

import AgreementList, { type AgreementListPage } from './AgreementList';

function page(overrides: Partial<AgreementListPage> = {}): AgreementListPage {
  return {
    workspace: { publicId: 'W', name: 'Synthetic Workspace' },
    listUrl: '/w/agreements',
    detailUrlTemplate: '/w/agreements/__ID__',
    newUrl: null,
    ...overrides,
  };
}

describe('AgreementList', () => {
  beforeEach(() => {
    globalThis.fetch = jest.fn(async () => ({
      ok: true,
      status: 200,
      text: async () => JSON.stringify({ data: [], meta: { next_cursor: null } }),
    })) as unknown as typeof globalThis.fetch;
  });

  it('lists the invitations that were not delivered', async () => {
    render(
      <AgreementList
        page={page({
          attention: [
            {
              envelopeId: 'E1',
              title: 'Synthetic NDA',
              recipientName: 'Sam Seller',
              recipientEmail: 'sam@seller.example.test',
              state: 'bounced',
              bounceType: 'hard',
              at: '2026-11-03T01:00:00Z',
              url: '/w/agreements/E1',
            },
          ],
        })}
      />,
    );

    const alert = screen.getByTestId('undelivered-alert');
    expect(alert).toHaveTextContent('An invitation was not delivered');
    expect(alert).toHaveTextContent('Sam Seller (sam@seller.example.test)');
    expect(alert).toHaveTextContent('bounced: the address does not accept mail');
    expect(screen.getByRole('link', { name: 'Synthetic NDA' })).toHaveAttribute('href', '/w/agreements/E1');
    await waitFor(() => expect(screen.getByText('No agreements yet.')).toBeInTheDocument());
  });

  it('lists the send requests waiting for this person and badges their rows', async () => {
    globalThis.fetch = jest.fn(async () => ({
      ok: true,
      status: 200,
      text: async () =>
        JSON.stringify({
          data: [
            {
              id: 'E1',
              title: 'Synthetic NDA',
              state: 'draft',
              signing_mode: 'sequential',
              source_template_version_id: null,
              created_at: '2026-11-01T00:00:00Z',
              sent_at: null,
              expires_at: null,
              completed_at: null,
              cancelled_at: null,
              declined_at: null,
              expired_at: null,
              recipients: [],
            },
            {
              id: 'E2',
              title: 'Synthetic lease',
              state: 'draft',
              signing_mode: 'sequential',
              source_template_version_id: null,
              created_at: '2026-11-01T00:00:00Z',
              sent_at: null,
              expires_at: null,
              completed_at: null,
              cancelled_at: null,
              declined_at: null,
              expired_at: null,
              recipients: [],
            },
          ],
          meta: { next_cursor: null },
        }),
    })) as unknown as typeof globalThis.fetch;

    render(
      <AgreementList
        page={page({
          approvals: [
            {
              requestId: 'R1',
              envelopeId: 'E1',
              title: 'Synthetic NDA',
              requestedBy: "Dana Buyer's agent (Synthetic agent)",
              requestedAt: '2026-11-02T00:00:00Z',
              expiresAt: '2026-11-09T00:00:00Z',
              url: '/w/agreements/E1',
            },
          ],
        })}
      />,
    );

    const alert = screen.getByTestId('approvals-alert');
    expect(alert).toHaveTextContent('An agent is waiting for your approval to send');
    expect(alert).toHaveTextContent("Dana Buyer's agent (Synthetic agent)");
    expect(alert).toHaveTextContent('Nothing has been sent.');

    await waitFor(() => expect(screen.getAllByRole('link', { name: 'Synthetic NDA' })).toHaveLength(2));
    // Only the row waiting for approval carries the badge.
    const badges = screen.getAllByTestId('approval-badge');
    expect(badges).toHaveLength(1);
    expect(badges[0]?.closest('li')).toHaveTextContent('Synthetic NDA');
    expect(screen.getByRole('link', { name: 'Synthetic lease' }).closest('li')).not.toHaveTextContent('Approval requested');
  });

  it('shows no alert when there is nothing to act on', async () => {
    render(<AgreementList page={page({ attention: [], approvals: [] })} />);

    await waitFor(() => expect(screen.getByText('No agreements yet.')).toBeInTheDocument());
    expect(screen.queryByTestId('undelivered-alert')).not.toBeInTheDocument();
    expect(screen.queryByTestId('approvals-alert')).not.toBeInTheDocument();
  });
});

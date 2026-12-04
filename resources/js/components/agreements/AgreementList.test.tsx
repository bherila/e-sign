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

  it('shows no alert when there is nothing to act on', async () => {
    render(<AgreementList page={page({ attention: [] })} />);

    await waitFor(() => expect(screen.getByText('No agreements yet.')).toBeInTheDocument());
    expect(screen.queryByTestId('undelivered-alert')).not.toBeInTheDocument();
  });
});

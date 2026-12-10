import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import ContractList, { type ContractListPage } from './ContractList';

function page(overrides: Partial<ContractListPage> = {}): ContractListPage {
  return {
    workspace: { publicId: 'W', name: 'Synthetic Workspace' },
    listUrl: '/w/contracts',
    detailUrlTemplate: '/w/contracts/__ID__',
    statuses: [{ value: 'active', label: 'Active' }],
    ...overrides,
  };
}

const ROW = {
  id: 'C1',
  title: 'Synthetic supply agreement',
  reference: 'SYN-001',
  status: 'active',
  counterparties: [
    { name: 'Sam Seller', email: 'sam@seller.example.test' },
    { name: null, email: 'buyer@buyer.example.test' },
  ],
  flags: [],
  ended_at: null,
  legal_hold: false,
  created_at: '2026-11-03T01:00:00Z',
  updated_at: '2026-11-03T01:00:00Z',
  instrument_count: 1,
};

function respondWith(data: unknown[]): jest.Mock {
  const fetchMock = jest.fn(async () => ({
    ok: true,
    status: 200,
    text: async () => JSON.stringify({ data, meta: { next_cursor: null } }),
  }));
  globalThis.fetch = fetchMock as unknown as typeof globalThis.fetch;

  return fetchMock;
}

function requestedUrls(fetchMock: jest.Mock): string[] {
  return fetchMock.mock.calls.map((call: unknown[]) => String(call[0]));
}

describe('ContractList', () => {
  it('offers the import form only to a role that may import', async () => {
    respondWith([]);

    const { unmount } = render(<ContractList page={page({ importUrl: '/w/contracts/import' })} />);
    expect(screen.getByRole('link', { name: 'Import a signed document' })).toHaveAttribute('href', '/w/contracts/import');
    await waitFor(() => expect(globalThis.fetch).toHaveBeenCalled());
    unmount();

    render(<ContractList page={page({ importUrl: null })} />);
    expect(screen.queryByRole('link', { name: 'Import a signed document' })).not.toBeInTheDocument();
    await waitFor(() => expect(globalThis.fetch).toHaveBeenCalled());
  });

  it('lists each contract with its counterparties, reference and status, linked to its page', async () => {
    respondWith([ROW]);

    render(<ContractList page={page()} />);

    const link = await screen.findByRole('link', { name: 'Synthetic supply agreement' });
    expect(link).toHaveAttribute('href', '/w/contracts/C1');
    expect(screen.getByText('Sam Seller, buyer@buyer.example.test · Ref. SYN-001')).toBeInTheDocument();
    // The chip and the row's badge both say it; the badge is the one inside the list.
    expect(within(screen.getByRole('list')).getByText('Active')).toBeInTheDocument();
    expect(screen.getByText(/1 document/)).toBeInTheDocument();
  });

  it('shows a contract left with no documents as such, and offers it as a filter', async () => {
    const fetchMock = respondWith([{ ...ROW, status: 'no_documents', instrument_count: 0 }]);

    render(
      <ContractList
        page={page({
          statuses: [
            { value: 'active', label: 'Active' },
            { value: 'no_documents', label: 'No documents' },
          ],
        })}
      />,
    );

    await screen.findByRole('link', { name: 'Synthetic supply agreement' });
    expect(within(screen.getByRole('list')).getByText('No documents')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'No documents' }));
    await waitFor(() => expect(requestedUrls(fetchMock)).toContain('/w/contracts?status=no_documents'));
  });

  it('says so when there are no contracts yet', async () => {
    respondWith([]);

    render(<ContractList page={page()} />);

    await waitFor(() => expect(screen.getByText('No contracts yet.')).toBeInTheDocument());
  });

  it('sends the status, counterparty and reference filters to the server', async () => {
    const fetchMock = respondWith([]);

    render(<ContractList page={page()} />);
    await waitFor(() => expect(screen.getByText('No contracts yet.')).toBeInTheDocument());

    fireEvent.click(screen.getByRole('button', { name: 'Active' }));
    fireEvent.change(screen.getByLabelText('Counterparty'), { target: { value: 'seller' } });
    fireEvent.change(screen.getByLabelText('Reference'), { target: { value: 'SYN-001' } });
    fireEvent.click(screen.getByRole('button', { name: 'Search' }));

    await waitFor(() =>
      expect(requestedUrls(fetchMock)).toContain('/w/contracts?status=active&counterparty=seller&reference=SYN-001'),
    );
    expect(screen.getByRole('button', { name: 'Active' })).toHaveAttribute('aria-pressed', 'true');
    await waitFor(() => expect(screen.getByText('No contracts match these filters.')).toBeInTheDocument());
  });
  it('offers "Show more" again when a filter changes while a page is still loading', async () => {
    // An earlier test leaves its filters in the address bar, and the list reads them on mount.
    window.history.replaceState(null, '', '/');

    // First page: one row and a cursor. The cursor request never answers, so "Show more" is
    // still in flight when the filter changes. The filtered list then has its own cursor.
    const fetchMock = jest.fn((input: unknown) => {
      const url = String(input);

      if (url.includes('cursor=')) {
        return new Promise(() => {});
      }

      const filtered = url.includes('status=active');

      return Promise.resolve({
        ok: true,
        status: 200,
        text: async () =>
          JSON.stringify({
            data: [{ ...ROW, id: filtered ? 'C2' : 'C1', title: filtered ? 'Filtered agreement' : ROW.title }],
            meta: { next_cursor: filtered ? 'next-filtered' : 'next-all' },
          }),
      });
    });
    globalThis.fetch = fetchMock as unknown as typeof globalThis.fetch;

    render(<ContractList page={page()} />);

    fireEvent.click(await screen.findByRole('button', { name: 'Show more' }));
    expect(await screen.findByRole('button', { name: 'Loading…' })).toBeDisabled();

    fireEvent.click(screen.getByRole('button', { name: 'Active' }));

    await screen.findByRole('link', { name: 'Filtered agreement' });
    const more = await screen.findByRole('button', { name: 'Show more' });
    expect(more).toBeEnabled();
    expect(screen.queryByRole('button', { name: 'Loading…' })).not.toBeInTheDocument();
  });

  it('filters on "Expiring soon" by date and shows the date that matters next', async () => {
    window.history.replaceState(null, '', '/');
    const fetchMock = respondWith([
      { ...ROW, status: 'expiring', ends_on: '2027-01-15', current_term_end: '2027-01-15' },
      { ...ROW, id: 'C2', title: 'Synthetic renewing agreement', status: 'expiring', notice_deadline: '2027-01-02' },
    ]);

    render(<ContractList page={page({ expiringSoonBefore: '2027-01-04', leadDays: 30 })} />);
    await screen.findByRole('link', { name: 'Synthetic supply agreement' });

    fireEvent.click(screen.getByRole('button', { name: 'Expiring soon' }));

    await waitFor(() => expect(requestedUrls(fetchMock)).toContain('/w/contracts?expiring_before=2027-01-04'));
    expect(screen.getByRole('button', { name: 'Expiring soon' })).toHaveAttribute('aria-pressed', 'true');
    expect(await screen.findByText(/^Ends /)).toBeInTheDocument();
    expect(screen.getByText(/^Notice by /)).toBeInTheDocument();
  });
});

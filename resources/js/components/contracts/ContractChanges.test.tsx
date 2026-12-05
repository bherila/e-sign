import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import ContractDetail, { type ContractPayload } from './ContractDetail';

/**
 * Changing a contract from its page: a recorded notice shown for what it is, recording one,
 * moving a document, the history a page at a time, and nothing offered to a read-only role.
 */

type Handler = (url: string, init?: RequestInit) => { status: number; body: unknown };

function mockFetch(handler: Handler): jest.Mock {
  const mock = jest.fn(async (input: string, init?: RequestInit) => {
    const { status, body } = handler(input, init);
    // jsdom has no Response; requestJson reads only these three members.
    return { ok: status >= 200 && status < 300, status, text: async () => JSON.stringify(body) };
  });
  globalThis.fetch = mock as unknown as typeof fetch;
  return mock;
}

const original = {
  id: 'I1',
  sequence: 1,
  kind: 'original' as const,
  restates: false,
  source: 'envelope',
  envelope_id: 'E1',
  executed_at: '2026-11-03T01:00:00Z',
  effective_at: null,
  attached_at: '2026-11-03T01:00:01Z',
  attached_by: { type: 'system', label: 'contracts.completion' },
};

const notice = {
  id: 'I2',
  sequence: 2,
  kind: 'termination' as const,
  restates: false,
  source: 'recorded',
  source_label: 'Recorded — not signed',
  envelope_id: null,
  imported_record: null,
  note: 'Synthetic termination for convenience',
  executed_at: '2027-01-15T00:00:00+00:00',
  effective_at: '2027-03-31T00:00:00+00:00',
  attached_at: '2027-01-15T10:00:00Z',
  attached_by: { type: 'user', label: 'Synthetic Clerk' },
};

function payload(writable: boolean, overrides: Partial<ContractPayload['contract']> = {}, extra: Partial<ContractPayload> = {}): ContractPayload {
  return {
    workspace: { publicId: 'W', name: 'Synthetic Workspace' },
    listUrl: '/w/contracts',
    sources: { I1: { url: '/w/agreements/E1', title: 'Synthetic supply agreement' }, I2: null },
    termsUrlTemplate: writable ? '/w/contracts/C1/instruments/__INSTRUMENT__/terms' : null,
    noticeUrl: writable ? '/w/contracts/C1/notices' : null,
    moveUrlTemplate: writable ? '/w/contracts/C1/instruments/__INSTRUMENT__/move' : null,
    sendUrl: writable ? '/w/agreements/new?contract=C1' : null,
    historyUrl: null,
    today: '2027-01-15',
    recordableKinds: [
      { value: 'termination', label: 'Termination' },
      { value: 'non_renewal_notice', label: 'Non-renewal notice' },
      { value: 'notice', label: 'Notice' },
    ],
    contract: {
      id: 'C1',
      title: 'Synthetic supply agreement',
      reference: 'SYN-1',
      status: 'active',
      counterparties: [],
      flags: [],
      ended_at: null,
      legal_hold: false,
      created_at: '2026-11-03T01:00:00Z',
      updated_at: '2026-11-03T01:00:00Z',
      instrument_count: 2,
      instruments: [original, notice],
      ...overrides,
    },
    ...extra,
  };
}

describe('Changing a contract', () => {
  it('shows a recorded notice as not signed, with its reason and calendar dates', () => {
    render(<ContractDetail payload={payload(false)} />);

    const documents = screen.getByRole('region', { name: 'Documents' });
    expect(within(documents).getByText('Recorded — not signed')).toBeInTheDocument();
    expect(within(documents).getByText('“Synthetic termination for convenience”')).toBeInTheDocument();
    expect(within(documents).getByText(/Jan 15, 2027/)).toBeInTheDocument();
    expect(within(documents).getByText(/Mar 31, 2027/)).toBeInTheDocument();
    expect(within(documents).getAllByText(/Signed here/)).toHaveLength(1);
  });

  it('offers nothing that changes the contract to a read-only role', () => {
    render(<ContractDetail payload={payload(false)} />);

    expect(screen.queryByRole('button', { name: 'Record a notice' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^Move the/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Send an agreement against this contract' })).not.toBeInTheDocument();
  });

  it('links to a new agreement sent against this contract', () => {
    render(<ContractDetail payload={payload(true)} />);

    expect(screen.getByRole('link', { name: 'Send an agreement against this contract' })).toHaveAttribute(
      'href',
      '/w/agreements/new?contract=C1',
    );
  });

  it('records a notice with its letter and shows the contract as the server answers', async () => {
    const answered = payload(true, {
      status: 'expiring',
      terminates_on: '2027-02-01',
      instruments: [original, { ...notice, effective_at: '2027-02-01T00:00:00+00:00' }],
    });
    const fetch = mockFetch(() => ({ status: 201, body: answered }));

    render(<ContractDetail payload={payload(true, { instruments: [original] })} />);

    fireEvent.click(screen.getByRole('button', { name: 'Record a notice' }));
    const form = screen.getByRole('form', { name: 'Record a notice' });
    expect(within(form).getByLabelText('Given on')).toHaveValue('2027-01-15');
    fireEvent.change(within(form).getByLabelText('Takes effect'), { target: { value: '2027-02-01' } });
    fireEvent.change(within(form).getByLabelText('Reason'), { target: { value: 'Synthetic termination for convenience' } });
    const letter = new File(['%PDF-1.7 synthetic'], 'letter.pdf', { type: 'application/pdf' });
    fireEvent.change(within(form).getByLabelText('The letter (PDF, optional)'), { target: { files: [letter] } });
    fireEvent.click(within(form).getByRole('button', { name: 'Record notice' }));

    await waitFor(() => expect(screen.queryByRole('form', { name: 'Record a notice' })).not.toBeInTheDocument());

    const [url, init] = fetch.mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/w/contracts/C1/notices');
    expect(init.method).toBe('POST');
    const body = init.body as FormData;
    expect(body.get('kind')).toBe('termination');
    expect(body.get('effective_date')).toBe('2027-02-01');
    expect(body.get('given_date')).toBe('2027-01-15');
    expect(body.get('reason')).toBe('Synthetic termination for convenience');
    expect((body.get('file') as File).name).toBe('letter.pdf');

    expect(screen.getByText('Recorded — not signed')).toBeInTheDocument();
    expect(screen.getByText('Expiring')).toBeInTheDocument();
  });

  it('shows the server’s reason beside the field when a notice is refused', async () => {
    mockFetch(() => ({
      status: 422,
      body: {
        error: {
          code: 'validation_failed',
          message: 'The notice could not be recorded.',
          details: { fields: { termination_effective_date: ['The termination would take effect before the contract does.'] } },
        },
      },
    }));

    render(<ContractDetail payload={payload(true)} />);

    fireEvent.click(screen.getByRole('button', { name: 'Record a notice' }));
    const form = screen.getByRole('form', { name: 'Record a notice' });
    fireEvent.change(within(form).getByLabelText('Takes effect'), { target: { value: '2020-01-01' } });
    fireEvent.change(within(form).getByLabelText('Reason'), { target: { value: 'Synthetic' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Record notice' }));

    expect(await within(form).findByText('The termination would take effect before the contract does.')).toBeInTheDocument();
    expect(within(form).getByText('The notice could not be recorded.')).toBeInTheDocument();
  });

  it('moves a document by reference with a reason and says where it went', async () => {
    const answered = {
      ...payload(true, { instruments: [original], instrument_count: 1 }),
      movedTo: { id: 'C2', title: 'Synthetic other agreement', url: '/w/contracts/C2' },
    };
    const fetch = mockFetch(() => ({ status: 200, body: answered }));

    render(<ContractDetail payload={payload(true)} />);

    fireEvent.click(screen.getByRole('button', { name: 'Move the termination (#2)' }));
    const form = screen.getByRole('form', { name: 'Move the termination (#2)' });
    fireEvent.change(within(form).getByLabelText('Contract to move it to'), { target: { value: ' SYN-2 ' } });
    fireEvent.change(within(form).getByLabelText('Reason'), { target: { value: 'Synthetic: filed under the wrong customer' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Move document' }));

    expect(await screen.findByText('Document moved')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Synthetic other agreement' })).toHaveAttribute('href', '/w/contracts/C2');
    expect(screen.queryByText('Recorded — not signed')).not.toBeInTheDocument();

    const [url, init] = fetch.mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/w/contracts/C1/instruments/I2/move');
    expect(JSON.parse(init.body as string)).toEqual({ to_contract: 'SYN-2', reason: 'Synthetic: filed under the wrong customer' });
  });

  it('says a legal hold refused the move', async () => {
    mockFetch(() => ({
      status: 409,
      body: { error: { code: 'conflict', message: 'Contract SYN-1 is under legal hold.', details: { reason: 'legal_hold' } } },
    }));

    render(<ContractDetail payload={payload(true)} />);

    fireEvent.click(screen.getByRole('button', { name: 'Move the original (#1)' }));
    const form = screen.getByRole('form', { name: 'Move the original (#1)' });
    fireEvent.change(within(form).getByLabelText('Contract to move it to'), { target: { value: 'SYN-2' } });
    fireEvent.change(within(form).getByLabelText('Reason'), { target: { value: 'Synthetic' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Move document' }));

    expect(await within(form).findByText('Contract SYN-1 is under legal hold.')).toBeInTheDocument();
  });

  it('says so when every document has been moved out', () => {
    render(
      <ContractDetail
        payload={payload(false, {
          instruments: [],
          instrument_count: 0,
          flags: [{ flag: 'no_documents', reason: 'Every document was moved.', raised_at: null }],
        })}
      />,
    );

    expect(screen.getByText('No documents: Every document was moved.')).toBeInTheDocument();
    expect(screen.getByText(/No documents are on file/)).toBeInTheDocument();
  });

  it('reads the history a page at a time, oldest first', async () => {
    const fetch = mockFetch((url) => {
      if (url === '/w/contracts/C1/history?limit=25') {
        return {
          status: 200,
          body: {
            data: [
              {
                type: 'contract_created',
                at: '2026-11-03T01:00:00Z',
                actor: { type: 'system', label: 'contracts.completion' },
                summary: 'Contract started by an agreement signed here.',
                details: {},
              },
            ],
            meta: { next_cursor: 'CUR1' },
          },
        };
      }

      if (url === '/w/contracts/C1/history?limit=25&cursor=CUR1') {
        return {
          status: 200,
          body: {
            data: [
              {
                type: 'notice_recorded',
                at: '2027-01-15T10:00:00Z',
                actor: { type: 'user', label: 'Synthetic Clerk' },
                summary: 'Termination (#2) recorded — not signed: Synthetic termination for convenience',
                details: {},
              },
            ],
            meta: { next_cursor: null },
          },
        };
      }

      return { status: 404, body: {} };
    });

    render(<ContractDetail payload={payload(false, {}, { historyUrl: '/w/contracts/C1/history' })} />);

    const history = screen.getByRole('region', { name: 'History' });
    expect(await within(history).findByText('Contract started by an agreement signed here.')).toBeInTheDocument();
    expect(within(history).getByText('Contract started')).toBeInTheDocument();

    fireEvent.click(within(history).getByRole('button', { name: 'Show more' }));

    expect(await within(history).findByText(/recorded — not signed: Synthetic termination/)).toBeInTheDocument();
    expect(within(history).getByText('Notice recorded')).toBeInTheDocument();
    expect(within(history).queryByRole('button', { name: 'Show more' })).not.toBeInTheDocument();

    const items = within(within(history).getByRole('list', { name: 'Contract history' })).getAllByRole('listitem');
    expect(items).toHaveLength(2);
    expect(items[0]).toHaveTextContent('Contract started');
    expect(fetch).toHaveBeenCalledTimes(2);
  });
});

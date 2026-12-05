import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import ContractDetail, { type ContractPayload } from './ContractDetail';

function payload(
  overrides: Partial<ContractPayload['contract']> = {},
  sources: ContractPayload['sources'] = {},
  termsUrlTemplate: string | null = null,
): ContractPayload {
  return {
    workspace: { publicId: 'W', name: 'Synthetic Workspace' },
    listUrl: '/w/contracts',
    termsUrlTemplate,
    sources: { I1: { url: '/w/agreements/E1', title: 'Synthetic supply agreement' }, ...sources },
    contract: {
      id: 'C1',
      title: 'Synthetic supply agreement',
      reference: null,
      status: 'active',
      counterparties: [{ name: 'Sam Seller', email: 'sam@seller.example.test' }],
      flags: [],
      ended_at: null,
      legal_hold: false,
      created_at: '2026-11-03T01:00:00Z',
      updated_at: '2026-11-03T01:00:00Z',
      instrument_count: 1,
      instruments: [
        {
          id: 'I1',
          sequence: 1,
          kind: 'original',
          restates: false,
          source: 'envelope',
          envelope_id: 'E1',
          executed_at: '2026-11-03T01:00:00Z',
          effective_at: null,
          attached_at: '2026-11-03T01:00:01Z',
          attached_by: { type: 'system', label: 'contracts.completion' },
          terms: { effective_date: '2027-01-01', term_end: '2027-12-31', notice_period_days: 60 },
        },
      ],
      ...overrides,
    },
  };
}

describe('ContractDetail', () => {
  it('shows the title, status, counterparties and each instrument linked to its agreement', () => {
    render(<ContractDetail payload={payload()} />);

    expect(screen.getByRole('heading', { level: 1, name: 'Synthetic supply agreement' })).toBeInTheDocument();
    expect(screen.getByText('Active')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Contracts' })).toHaveAttribute('href', '/w/contracts');

    const parties = screen.getByRole('region', { name: 'Counterparties' });
    expect(within(parties).getByText('Sam Seller (sam@seller.example.test)')).toBeInTheDocument();

    const documents = screen.getByRole('region', { name: 'Documents' });
    expect(within(documents).getByText('Original')).toBeInTheDocument();
    expect(within(documents).getByRole('link', { name: 'Synthetic supply agreement' })).toHaveAttribute('href', '/w/agreements/E1');
  });

  it('lists an instrument whose agreement is gone without a dead link', () => {
    render(<ContractDetail payload={payload({}, { I1: null })} />);

    const documents = screen.getByRole('region', { name: 'Documents' });
    expect(within(documents).queryByRole('link')).not.toBeInTheDocument();
    expect(within(documents).getByText('Signed here (the agreement is no longer available)')).toBeInTheDocument();
  });

  it('says when a legal hold covers the contract', () => {
    render(<ContractDetail payload={payload({ legal_hold: true })} />);

    expect(screen.getByText('Under legal hold')).toBeInTheDocument();
  });

  it('says a contract without terms stays active, and offers no form to a read-only role', () => {
    render(<ContractDetail payload={payload()} />);

    const terms = screen.getByRole('region', { name: 'Terms' });
    expect(within(terms).getByText(/No terms recorded yet/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Edit terms' })).not.toBeInTheDocument();
    expect(screen.queryByRole('region', { name: 'Term history' })).not.toBeInTheDocument();
  });

  it('shows the effective terms, who set them, the derived dates and the history', () => {
    render(<ContractDetail payload={withTerms()} />);

    const terms = screen.getByRole('region', { name: 'Terms' });
    expect(within(terms).getByText('Terminates on Mar 1, 2027.')).toBeInTheDocument();
    expect(within(terms).getByText('Term end')).toBeInTheDocument();
    expect(within(terms).getByText('Notice period')).toBeInTheDocument();
    expect(within(terms).getByText('60 days')).toBeInTheDocument();
    expect(within(terms).getAllByText(/from Original \(#1\)/).length).toBeGreaterThan(0);

    const history = screen.getByRole('region', { name: 'Term history' });
    expect(within(history).getByText('Synthetic Clerk')).toBeInTheDocument();
    expect(within(history).getByText('“Read from the signed copy”')).toBeInTheDocument();
    expect(within(history).getByText('Notice period: 60 days')).toBeInTheDocument();
  });

  it('says which terms were read from signed field values, and from which field', () => {
    render(
      <ContractDetail
        payload={withTerms({
          term_history: [
            {
              id: 'T1',
              change_id: 'CH1',
              instrument_id: 'I1',
              instrument_kind: 'original',
              instrument_sequence: 1,
              field: 'notice_period_days',
              value: 60,
              note: 'From signed field values.',
              set_at: '2026-11-04T10:00:00Z',
              set_by: { type: 'system', label: 'contracts.completion' },
              source: 'field_value',
              source_field_id: 'notice_days',
            },
          ],
        })}
      />,
    );

    const terms = screen.getByRole('region', { name: 'Terms' });
    expect(within(terms).getAllByText(/, from signed field values/)).toHaveLength(1);

    const history = screen.getByRole('region', { name: 'Term history' });
    expect(within(history).getByText(/\(from field notice_days\)/)).toBeInTheDocument();
  });

  it('does not credit signed field values with a term entered by hand', () => {
    render(<ContractDetail payload={withTerms()} />);

    expect(screen.queryByText(/from signed field values/)).not.toBeInTheDocument();
    expect(screen.queryByText(/\(from field /)).not.toBeInTheDocument();
  });

  it('does not say a terminated contract renews', () => {
    render(<ContractDetail payload={withTerms({ status: 'terminated', terminates_on: '2027-03-01', ends_on: '2027-03-01' })} />);

    const terms = screen.getByRole('region', { name: 'Terms' });
    expect(within(terms).queryByText(/renews automatically/)).not.toBeInTheDocument();
    expect(within(terms).queryByText(/Terminates on/)).not.toBeInTheDocument();
  });

  it('sends only the fields that changed, with the reason, and shows what the server answers', async () => {
    const answered = withTerms({ status: 'expiring' });
    const fetchMock = jest.fn(async () => ({ ok: true, status: 200, text: async () => JSON.stringify(answered) }));
    globalThis.fetch = fetchMock as unknown as typeof globalThis.fetch;

    render(<ContractDetail payload={withTerms({}, '/w/contracts/C1/instruments/__INSTRUMENT__/terms')} />);

    fireEvent.click(screen.getByRole('button', { name: 'Edit terms' }));
    const form = screen.getByRole('form', { name: 'Terms of the original' });
    fireEvent.change(within(form).getByLabelText('Notice period (days)'), { target: { value: '90' } });
    fireEvent.change(within(form).getByLabelText('Reason for the change'), { target: { value: 'Corrected' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Save terms' }));

    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
    const [url, init] = fetchMock.mock.calls[0] as unknown as [string, RequestInit];
    expect(url).toBe('/w/contracts/C1/instruments/I1/terms');
    expect(init.method).toBe('POST');
    expect(JSON.parse(init.body as string)).toEqual({ terms: { notice_period_days: 90 }, note: 'Corrected' });

    await waitFor(() => expect(screen.getByText('Expiring')).toBeInTheDocument());
    expect(screen.queryByRole('form', { name: 'Terms of the original' })).not.toBeInTheDocument();
  });

  it('puts a refusal beside the field it is about', async () => {
    globalThis.fetch = jest.fn(async () => ({
      ok: false,
      status: 422,
      text: async () =>
        JSON.stringify({
          error: {
            code: 'validation_failed',
            message: 'Auto-renew needs a renewal term.',
            details: { fields: { 'terms.renewal_term_months': ['Auto-renew needs a renewal term: how many months each renewal runs.'] } },
          },
        }),
    })) as unknown as typeof globalThis.fetch;

    render(<ContractDetail payload={payload({}, {}, '/w/t/__INSTRUMENT__')} />);

    fireEvent.click(screen.getByRole('button', { name: 'Edit terms' }));
    const form = screen.getByRole('form', { name: 'Terms of the original' });
    fireEvent.change(within(form).getByLabelText('Auto-renew'), { target: { value: 'yes' } });
    fireEvent.change(within(form).getByLabelText('Reason for the change'), { target: { value: 'Renews' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Save terms' }));

    expect(await within(form).findByText('Auto-renew needs a renewal term: how many months each renewal runs.')).toBeInTheDocument();
  });

  it('labels an imported instrument, says how its hash checked out, and links its PDF', () => {
    const imported = payload(
      {
        flags: [{ flag: 'original_not_on_file', reason: 'Only an amendment (#1) is on file.', raised_at: null }],
        instruments: [
          {
            id: 'I2',
            sequence: 1,
            kind: 'amendment',
            restates: false,
            source: 'imported',
            source_label: 'Imported — not executed here',
            envelope_id: null,
            executed_at: '2025-01-10T00:00:00+00:00',
            effective_at: '2025-02-01T00:00:00+00:00',
            attached_at: '2026-11-03T01:00:01Z',
            attached_by: { type: 'user', label: 'Synthetic Clerk' },
            imported_record: {
              id: 'R1',
              label: 'Imported — not executed here',
              file_name: 'synthetic-amendment.pdf',
              sha256: 'a'.repeat(64),
              bytes: 1200,
              source: { system: 'legacy-dms', id: 'DOC-1', hash: 'b'.repeat(64), hash_algorithm: 'sha256' },
              verification: 'mismatched',
              embedded_signatures: 'not_validated',
              note: 'Combined scan',
              imported_at: '2026-11-03T01:00:01Z',
              imported_by: { type: 'user', label: 'Synthetic Clerk' },
              bytes_purged_at: null,
            },
          },
        ],
      },
      { I1: null, I2: { url: '/w/contracts/C1/instruments/I2/document', title: 'synthetic-amendment.pdf', download: true } },
    );

    render(<ContractDetail payload={{ ...imported, importUrl: '/w/contracts/import?contract=C1' }} />);

    const documents = screen.getByRole('region', { name: 'Documents' });
    expect(within(documents).getByText('Imported — not executed here')).toBeInTheDocument();
    expect(within(documents).getByText(/Source hash did not match/)).toBeInTheDocument();
    expect(within(documents).getByText(/Signatures in the PDF not validated/)).toBeInTheDocument();
    expect(within(documents).getByText(/legacy-dms \(DOC-1\)/)).toBeInTheDocument();
    expect(within(documents).getByRole('link', { name: 'synthetic-amendment.pdf' })).toHaveAttribute(
      'href',
      '/w/contracts/C1/instruments/I2/document',
    );
    expect(within(documents).getByRole('link', { name: 'Import a document' })).toHaveAttribute('href', '/w/contracts/import?contract=C1');
    expect(screen.getByText(/Original not on file/)).toBeInTheDocument();
    // A calendar day, not an instant moved into the viewer's zone.
    expect(within(documents).getByText(/Executed/).textContent).toContain('2025');
  });

  it("shows a signed instrument's effective date as the calendar day it names, in any zone", () => {
    // A viewer west of UTC: anything formatted without an explicit zone is read in Los Angeles.
    const spy = jest
      .spyOn(Date.prototype, 'toLocaleDateString')
      .mockImplementation(function (this: Date, locales?: Intl.LocalesArgument, options?: Intl.DateTimeFormatOptions) {
        return new Intl.DateTimeFormat(locales, { timeZone: 'America/Los_Angeles', ...options }).format(this);
      });

    try {
      const base = payload();
      const [first] = base.contract.instruments;

      if (!first) throw new Error('The payload has an instrument.');

      const signed = {
        ...base,
        contract: {
          ...base.contract,
          instruments: [{ ...first, source: 'envelope' as const, effective_at: '2026-06-15T00:00:00+00:00' }],
        },
      };

      const { container } = render(<ContractDetail payload={signed} />);
      const effective = container.querySelector('time[datetime="2026-06-15T00:00:00+00:00"]')?.textContent ?? '';

      expect(effective).toContain('15');
      expect(effective).not.toContain('14');
    } finally {
      spy.mockRestore();
    }
  });

  it('says when retention removed an imported document and offers no import to a read-only role', () => {
    const base = payload();
    const instrument = base.contract.instruments[0];

    if (!instrument) throw new Error('No instrument.');

    const purged = payload(
      {
        instruments: [
          {
            ...instrument,
            source: 'imported',
            envelope_id: null,
            imported_record: {
              id: 'R1',
              label: 'Imported — not executed here',
              file_name: null,
              sha256: 'a'.repeat(64),
              bytes: 1200,
              source: { system: 'web-upload', id: 'a'.repeat(64), hash: null, hash_algorithm: null },
              verification: 'unverifiable',
              embedded_signatures: 'not_validated',
              note: null,
              imported_at: '2026-11-03T01:00:01Z',
              imported_by: { type: 'user', label: 'Synthetic Clerk' },
              bytes_purged_at: '2032-01-01T00:00:00+00:00',
            },
          },
        ],
      },
      { I1: null },
    );

    render(<ContractDetail payload={{ ...purged, importUrl: null }} />);

    const documents = screen.getByRole('region', { name: 'Documents' });
    expect(within(documents).queryByRole('link')).not.toBeInTheDocument();
    expect(within(documents).getByText(/retention removed the document/)).toBeInTheDocument();
    expect(within(documents).getByText(/No source hash to check/)).toBeInTheDocument();
  });
});

function withTerms(overrides: Partial<ContractPayload['contract']> = {}, termsUrl: string | null = null): ContractPayload {
  return payload(
    {
      status: 'active',
      current_term_end: '2027-12-31',
      terminates_on: '2027-03-01',
      ends_on: '2027-03-01',
      terms: {
        effective_date: { value: '2027-01-01', instrument_id: 'I1' },
        term_end: { value: '2027-12-31', instrument_id: 'I1' },
        auto_renew: { value: null, instrument_id: null },
        renewal_term_months: { value: null, instrument_id: null },
        notice_period_days: { value: 60, instrument_id: 'I1' },
        termination_effective_date: { value: '2027-03-01', instrument_id: 'I1' },
      },
      term_history: [
        {
          id: 'T1',
          change_id: 'CH1',
          instrument_id: 'I1',
          instrument_kind: 'original',
          instrument_sequence: 1,
          field: 'notice_period_days',
          value: 60,
          note: 'Read from the signed copy',
          set_at: '2026-11-04T10:00:00Z',
          set_by: { type: 'user', label: 'Synthetic Clerk' },
        },
      ],
      ...overrides,
    },
    {},
    termsUrl,
  );
}

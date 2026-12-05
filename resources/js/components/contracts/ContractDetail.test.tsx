import { render, screen, within } from '@testing-library/react';

import ContractDetail, { type ContractPayload } from './ContractDetail';

function payload(overrides: Partial<ContractPayload['contract']> = {}, sources: ContractPayload['sources'] = {}): ContractPayload {
  return {
    workspace: { publicId: 'W', name: 'Synthetic Workspace' },
    listUrl: '/w/contracts',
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
});

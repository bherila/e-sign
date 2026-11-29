import {
  newParty,
  partiesOf,
  type Party,
  partyIdFrom,
  partyProblems,
  recipientsOf,
  signingOrderOf,
  starterSchema,
  withParties,
} from './parties';

function party(overrides: Partial<Party>): Party {
  return { id: 'buyer', role: 'Buyer', designation: 'signer', step: 1, name: '', email: '', ...overrides };
}

describe('signingOrderOf', () => {
  it('groups shared steps, renumbers gaps and leaves cc out', () => {
    const parties = [
      party({ id: 'a', step: 1 }),
      party({ id: 'b', step: 3 }),
      party({ id: 'c', step: 3, designation: 'approver' }),
      party({ id: 'd', step: 0, designation: 'cc' }),
    ];

    expect(signingOrderOf(parties)).toEqual([['a'], ['b', 'c']]);
  });
});

describe('recipientsOf', () => {
  it('gives a party without contacts an undeliverable placeholder and omits the default designation', () => {
    expect(recipientsOf([party({}), party({ id: 'copy', role: 'Legal', designation: 'cc', email: 'legal@example.test' })])).toEqual([
      { id: 'buyer', name: 'Buyer', email: 'buyer@placeholder.invalid', role: 'Buyer' },
      { id: 'copy', name: 'Legal', email: 'legal@example.test', role: 'Legal', designation: 'cc' },
    ]);
  });
});

describe('partiesOf', () => {
  it('reads steps back from signing_order and hides placeholder contacts', () => {
    const schema = starterSchema('doc', [party({ id: 'a', role: 'Buyer' }), party({ id: 'b', role: 'Seller', step: 2, name: 'Sam', email: 'sam@example.test' })]);

    expect(partiesOf(schema)).toEqual([
      { id: 'a', role: 'Buyer', designation: 'signer', step: 1, name: '', email: '' },
      { id: 'b', role: 'Seller', designation: 'signer', step: 2, name: 'Sam', email: 'sam@example.test' },
    ]);
  });
});

describe('withParties', () => {
  it('lifts an older document to 1.2 only when a designation needs it', () => {
    const old = { schema_version: '1.0' as const, recipients: [], signing_order: [] };

    expect(withParties(old, [party({})]).schema_version).toBe('1.0');
    expect(withParties(old, [party({}), party({ id: 'x', role: 'Copy', designation: 'cc' })]).schema_version).toBe('1.2');
  });
});

describe('partyIdFrom and newParty', () => {
  it('makes unique schema identifiers', () => {
    expect(partyIdFrom('Buyer Co.', [])).toBe('buyer_co');
    expect(partyIdFrom('Buyer', ['buyer'])).toBe('buyer_2');
    expect(partyIdFrom('!!!', [])).toBe('party');
  });

  it('puts a new signer in the next step and a copy in none', () => {
    const existing = [party({ id: 'signer_1', role: 'Signer 1', step: 2 })];

    expect(newParty(existing).step).toBe(3);
    expect(newParty(existing, 'cc').step).toBe(0);
  });
});

describe('partyProblems', () => {
  it('needs a signer, distinct roles and, when sending, real contacts', () => {
    expect(partyProblems([party({ designation: 'approver' })], { requireContacts: false })).toContain('Add at least one signer.');
    expect(partyProblems([party({}), party({ id: 'b' })], { requireContacts: false })[0]).toMatch(/Two parties are called/);
    expect(partyProblems([party({ email: 'x@placeholder.invalid', name: 'X' })], { requireContacts: true })).toEqual([
      'Buyer needs a real email address.',
    ]);
    expect(partyProblems([party({ name: 'Dana', email: 'dana@example.test' })], { requireContacts: true })).toEqual([]);
  });
});

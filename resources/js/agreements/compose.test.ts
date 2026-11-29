import type { FieldDefinition } from '@/schema/fieldSchema';

import { clearedSenderValues, missingSenderValues, senderFields, templateRecipientsPayload, valuesPayload } from './compose';

function field(overrides: Partial<FieldDefinition>): FieldDefinition {
  return {
    id: 'f',
    recipient_id: 'buyer',
    type: 'text',
    page: 1,
    rect: { x: 0, y: 0, width: 10, height: 10 },
    required: true,
    read_only: false,
    ...overrides,
  } as FieldDefinition;
}

describe('senderFields', () => {
  const fields = [
    field({ id: 'effective', type: 'agreement_date', read_only: true }),
    field({ id: 'sig', type: 'signature', read_only: true }),
    field({ id: 'buyer_note', type: 'text', recipient_id: 'buyer' }),
    field({ id: 'seller_note', type: 'text', recipient_id: 'seller' }),
    field({ id: 'seller_name', type: 'name', recipient_id: 'seller' }),
  ];

  it('offers read-only fields and later steps’ material fields, never marks or signer-specific ones', () => {
    expect(senderFields({ fields, signing_order: [['buyer'], ['seller']] }).map((f) => f.id)).toEqual(['effective', 'seller_note']);
  });

  it('offers every material field in parallel mode, where content freezes at send', () => {
    expect(senderFields({ fields, signing_order: [['buyer']] }, 'parallel').map((f) => f.id)).toEqual(['effective', 'buyer_note', 'seller_note']);
  });

  it('treats a shared first step as acting after the freeze', () => {
    expect(senderFields({ fields, signing_order: [['buyer', 'seller']] }).map((f) => f.id)).toEqual([
      'effective',
      'buyer_note',
      'seller_note',
    ]);
  });
});

describe('values', () => {
  const fields = [field({ id: 'a', label: 'Effective date', type: 'agreement_date', read_only: true }), field({ id: 'b', type: 'checkbox', read_only: true, required: false })];

  it('lists required fields still empty and sends only what was entered', () => {
    expect(missingSenderValues(fields, {})).toEqual(['Effective date']);
    expect(valuesPayload(fields, { a: ' 2026-12-01 ', b: false })).toEqual({ a: '2026-12-01', b: false });
  });
});

describe('clearedSenderValues', () => {
  it('names a saved value the sender emptied, which a draft correction cannot remove', () => {
    const fields = [field({ id: 'a', label: 'Note', read_only: true }), field({ id: 'b', label: 'Other', read_only: true })];

    expect(clearedSenderValues(fields, { a: 'old', b: 'kept' }, { a: '  ', b: 'kept' })).toEqual(['Note']);
    expect(clearedSenderValues(fields, { a: 'old' }, { a: 'new' })).toEqual([]);
  });
});

describe('templateRecipientsPayload', () => {
  it('addresses template parties by id and sends added people as copies', () => {
    const payload = templateRecipientsPayload(
      [
        { id: 'buyer', role: 'Buyer', designation: 'signer', step: 1, name: 'Dana', email: 'dana@example.test' },
        { id: 'copy_1', role: 'Copy 1', designation: 'cc', step: 0, name: '', email: 'legal@example.test' },
      ],
      new Set(['buyer']),
    );

    expect(payload).toEqual({
      recipients: [{ id: 'buyer', name: 'Dana', email: 'dana@example.test' }],
      copies: [{ name: '', email: 'legal@example.test' }],
    });
  });
});

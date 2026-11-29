import { describeEvent } from './timeline';

describe('describeEvent', () => {
  it('names the recipient a recipient event is about', () => {
    expect(
      describeEvent({
        event: 'signing_request.recipient.signed',
        payload: { recipients: [{ name: 'Dana Buyer', email: 'dana@buyer.example.test', designation: 'Signer' }] },
      }),
    ).toBe('Signed — Dana Buyer');
  });

  it('says approved for an approver', () => {
    expect(
      describeEvent({
        event: 'signing_request.recipient.signed',
        payload: { recipients: [{ name: null, email: 'pat@example.test', designation: 'Approver' }] },
      }),
    ).toBe('Approved — pat@example.test');
  });

  it('does not name anyone on an envelope event, even though its payload lists everyone', () => {
    expect(
      describeEvent({
        event: 'signing_request.sent',
        payload: { recipients: [{ name: 'Dana Buyer' }, { name: 'Sam Seller' }] },
      }),
    ).toBe('Sent for signature');
  });

  it('shows an unknown event by its name rather than dropping it', () => {
    expect(describeEvent({ event: 'esign.something_new', payload: null })).toBe('esign.something_new');
  });
});

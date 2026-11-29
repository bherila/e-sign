import { errorFrom, RequestError } from './requestJson';

describe('errorFrom', () => {
  it('keeps the envelope service message, code and problems', () => {
    const error = errorFrom(422, {
      error: { code: 'send_preconditions_failed', message: 'This envelope cannot be sent yet.', details: { problems: ['a', 'b'] } },
    });

    expect(error).toBeInstanceOf(RequestError);
    expect(error.message).toBe('This envelope cannot be sent yet.');
    expect(error.code).toBe('send_preconditions_failed');
    expect(error.details.problems).toEqual(['a', 'b']);
  });

  it('puts a Laravel validation message beside its field', () => {
    const error = errorFrom(422, { message: 'The given data was invalid.', errors: { email_reply_to: ['Enter an email address.'] } });

    expect(error.forField('email_reply_to')).toBe('Enter an email address.');
    expect(error.forField('display_name')).toBeUndefined();
  });

  it('explains an expired session instead of a bare status', () => {
    expect(errorFrom(419, null).message).toMatch(/session expired/i);
  });

  it('never throws on a body it does not understand', () => {
    expect(errorFrom(500, '<html>').message).toBe('The request failed (500).');
  });
});

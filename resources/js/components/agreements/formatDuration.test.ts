import { formatDuration } from './AgreementDetail';

describe('formatDuration', () => {
  it('states the exact window rather than rounding to days', () => {
    expect(formatDuration(168)).toBe('7 days');
    expect(formatDuration(36)).toBe('1 day 12 hours');
    expect(formatDuration(1)).toBe('1 hour');
    expect(formatDuration(24)).toBe('1 day');
  });
});

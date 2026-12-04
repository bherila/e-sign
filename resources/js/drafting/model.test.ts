import { draftVariables, engineErrors, valueOf, valuesFor, variableLabel } from './model';

describe('draftVariables', () => {
  it('lists each name once in order of first use', () => {
    expect(draftVariables('{{client}} pays {{ fee }} from {{  start_date }} — {{ client }}')).toEqual(['client', 'fee', 'start_date']);
  });

  it('ignores anything between double braces that is not a bare lowercase name', () => {
    expect(draftVariables('\\textbf{{\\large x}} {{ Client }} {{ 9a }} {{ a-b }} {{}}')).toEqual([]);
  });
});

describe('valueOf', () => {
  it('reads only what was entered, never Object.prototype', () => {
    expect(valueOf({}, 'constructor')).toBe('');
    expect(valueOf({}, 'to_string')).toBe('');
    expect(valueOf({ constructor: 'Acme' }, 'constructor')).toBe('Acme');
    expect(valuesFor(['constructor', 'valueOf'], {})).toEqual({ constructor: '', valueOf: '' });
  });
});

describe('valuesFor', () => {
  it('sends only the names the source uses, blank when not filled in', () => {
    expect(valuesFor(['a', 'b'], { a: 'x', stale: 'y' })).toEqual({ a: 'x', b: '' });
  });
});

describe('variableLabel', () => {
  it('reads a name as words', () => {
    expect(variableLabel('client_name')).toBe('Client name');
  });
});

describe('engineErrors', () => {
  it('keeps only the text lines', () => {
    expect(engineErrors({ errors: ['draft.tex:3: Undefined control sequence.', 4] })).toEqual(['draft.tex:3: Undefined control sequence.']);
    expect(engineErrors({})).toEqual([]);
  });
});

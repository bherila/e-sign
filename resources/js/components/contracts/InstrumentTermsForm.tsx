import { type FormEvent, useId, useState } from 'react';

import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { type ContractInstrument, kindLabel, type TermFieldName, type TermValue } from '@/contracts/model';
import { RequestError, requestJson } from '@/lib/requestJson';

interface InstrumentTermsFormProps<T> {
  instrument: ContractInstrument;
  /** Where to POST `{terms, note}`. */
  url: string;
  onSaved: (payload: T) => void;
  onCancel: () => void;
}

interface FormState {
  effective_date: string;
  term_end: string;
  evergreen: boolean;
  auto_renew: '' | 'yes' | 'no';
  renewal_term_months: string;
  notice_period_days: string;
  termination_effective_date: string;
}

function initialState(terms: ContractInstrument['terms']): FormState {
  const value = (field: TermFieldName): TermValue | undefined => terms?.[field];
  const text = (field: TermFieldName): string => {
    const current = value(field);

    return current === undefined || current === null ? '' : String(current);
  };
  const autoRenew = value('auto_renew');

  return {
    effective_date: text('effective_date'),
    term_end: text('term_end'),
    evergreen: terms !== undefined && 'term_end' in terms && value('term_end') === null,
    auto_renew: autoRenew === true ? 'yes' : autoRenew === false ? 'no' : '',
    renewal_term_months: text('renewal_term_months'),
    notice_period_days: text('notice_period_days'),
    termination_effective_date: text('termination_effective_date'),
  };
}

function countOrNull(value: string): number | string | null {
  const trimmed = value.trim();

  if (trimmed === '') return null;

  // Sent as typed when it is not a whole number, so the server's own sentence explains why.
  return /^\d+$/.test(trimmed) ? Number(trimmed) : trimmed;
}

/**
 * Only what the person changed. A field that was never set on this instrument and is still
 * empty is not sent: sending null would record "none" on this instrument and override what an
 * earlier instrument said. Emptying a field this instrument did set records null, which is a
 * correction like any other.
 */
function changesBetween(before: FormState, after: FormState, isTermination: boolean): Record<string, TermValue> {
  const changes: Record<string, TermValue> = {};

  if (after.effective_date !== before.effective_date) changes.effective_date = after.effective_date || null;

  if (after.evergreen !== before.evergreen || (!after.evergreen && after.term_end !== before.term_end)) {
    changes.term_end = after.evergreen ? null : after.term_end || null;
  }

  if (after.auto_renew !== before.auto_renew) {
    changes.auto_renew = after.auto_renew === '' ? null : after.auto_renew === 'yes';
  }

  if (after.renewal_term_months !== before.renewal_term_months) {
    changes.renewal_term_months = countOrNull(after.renewal_term_months);
  }

  if (after.notice_period_days !== before.notice_period_days) {
    changes.notice_period_days = countOrNull(after.notice_period_days);
  }

  if (isTermination && after.termination_effective_date !== before.termination_effective_date) {
    changes.termination_effective_date = after.termination_effective_date || null;
  }

  return changes;
}

function FieldError({ message }: { message: string | undefined }) {
  return message ? <p className='text-destructive text-sm'>{message}</p> : null;
}

/**
 * Edit the terms one instrument carries, with the reason for the change.
 *
 * Saving appends entries — nothing already recorded is overwritten — and the server answers with
 * the contract as the change leaves it, status included.
 */
export default function InstrumentTermsForm<T>({ instrument, url, onSaved, onCancel }: InstrumentTermsFormProps<T>) {
  const [initial] = useState(() => initialState(instrument.terms));
  const [state, setState] = useState<FormState>(initial);
  const [note, setNote] = useState('');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<RequestError | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const id = useId();
  const isTermination = instrument.kind === 'termination';

  function update<K extends keyof FormState>(key: K, value: FormState[K]): void {
    setState((current) => ({ ...current, [key]: value }));
  }

  async function submit(event: FormEvent<HTMLFormElement>): Promise<void> {
    event.preventDefault();
    setError(null);
    setMessage(null);

    const terms = changesBetween(initial, state, isTermination);

    if (Object.keys(terms).length === 0) {
      setMessage('Nothing has changed.');

      return;
    }

    setSaving(true);

    try {
      onSaved(await requestJson<T>(url, 'POST', { terms, note }));
    } catch (failure) {
      setError(failure instanceof RequestError ? failure : new RequestError('The terms could not be saved.', 0));
    } finally {
      setSaving(false);
    }
  }

  const fieldError = (field: string): string | undefined => error?.forField(`terms.${field}`);

  return (
    <form
      aria-label={`Terms of the ${kindLabel(instrument.kind).toLowerCase()}`}
      className='grid gap-4 rounded-lg border p-4'
      onSubmit={(event) => void submit(event)}
    >
      <p className='text-muted-foreground text-sm'>
        Dates are calendar dates. Saving adds to the history; earlier entries are kept.
      </p>

      <div className='grid gap-4 sm:grid-cols-2'>
        <div className='grid gap-1'>
          <label htmlFor={`${id}-effective`} className='text-sm font-medium'>
            Effective date
          </label>
          <Input
            id={`${id}-effective`}
            type='date'
            value={state.effective_date}
            aria-invalid={fieldError('effective_date') ? true : undefined}
            onChange={(event) => update('effective_date', event.target.value)}
          />
          <FieldError message={fieldError('effective_date')} />
        </div>

        <div className='grid gap-1'>
          <label htmlFor={`${id}-term-end`} className='text-sm font-medium'>
            Term end (last day)
          </label>
          <Input
            id={`${id}-term-end`}
            type='date'
            value={state.term_end}
            disabled={state.evergreen}
            aria-invalid={fieldError('term_end') ? true : undefined}
            onChange={(event) => update('term_end', event.target.value)}
          />
          <label className='flex items-center gap-2 text-sm'>
            <input
              type='checkbox'
              checked={state.evergreen}
              onChange={(event) => update('evergreen', event.target.checked)}
            />
            No fixed end (evergreen)
          </label>
          <FieldError message={fieldError('term_end')} />
        </div>

        <div className='grid gap-1'>
          <label htmlFor={`${id}-auto-renew`} className='text-sm font-medium'>
            Auto-renew
          </label>
          <select
            id={`${id}-auto-renew`}
            value={state.auto_renew}
            className='border-input h-9 rounded-md border bg-transparent px-3 text-sm'
            onChange={(event) => update('auto_renew', event.target.value as FormState['auto_renew'])}
          >
            <option value=''>Not set</option>
            <option value='yes'>Yes</option>
            <option value='no'>No</option>
          </select>
          <FieldError message={fieldError('auto_renew')} />
        </div>

        <div className='grid gap-1'>
          <label htmlFor={`${id}-renewal`} className='text-sm font-medium'>
            Renewal term (months)
          </label>
          <Input
            id={`${id}-renewal`}
            inputMode='numeric'
            value={state.renewal_term_months}
            aria-invalid={fieldError('renewal_term_months') ? true : undefined}
            onChange={(event) => update('renewal_term_months', event.target.value)}
          />
          <FieldError message={fieldError('renewal_term_months')} />
        </div>

        <div className='grid gap-1'>
          <label htmlFor={`${id}-notice`} className='text-sm font-medium'>
            Notice period (days)
          </label>
          <Input
            id={`${id}-notice`}
            inputMode='numeric'
            value={state.notice_period_days}
            aria-invalid={fieldError('notice_period_days') ? true : undefined}
            onChange={(event) => update('notice_period_days', event.target.value)}
          />
          <FieldError message={fieldError('notice_period_days')} />
        </div>

        {isTermination ? (
          <div className='grid gap-1'>
            <label htmlFor={`${id}-termination`} className='text-sm font-medium'>
              Termination effective date
            </label>
            <Input
              id={`${id}-termination`}
              type='date'
              value={state.termination_effective_date}
              aria-invalid={fieldError('termination_effective_date') ? true : undefined}
              onChange={(event) => update('termination_effective_date', event.target.value)}
            />
            <FieldError message={fieldError('termination_effective_date')} />
          </div>
        ) : null}
      </div>

      <div className='grid gap-1'>
        <label htmlFor={`${id}-note`} className='text-sm font-medium'>
          Reason for the change
        </label>
        <Textarea
          id={`${id}-note`}
          value={note}
          required
          maxLength={1000}
          placeholder='For example: terms read from the signed copy, clause 12'
          onChange={(event) => setNote(event.target.value)}
        />
        <FieldError message={error?.forField('note')} />
      </div>

      {error ? (
        <Alert variant='destructive'>
          <AlertDescription>{error.message}</AlertDescription>
        </Alert>
      ) : null}
      {message ? <p className='text-muted-foreground text-sm'>{message}</p> : null}

      <div className='flex gap-2'>
        <Button type='submit' disabled={saving}>
          {saving ? 'Saving…' : 'Save terms'}
        </Button>
        <Button type='button' variant='outline' onClick={onCancel} disabled={saving}>
          Cancel
        </Button>
      </div>
    </form>
  );
}

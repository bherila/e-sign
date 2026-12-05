import { type FormEvent, useId, useState } from 'react';

import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import type { KindOption } from '@/contracts/model';
import { RequestError, requestJson } from '@/lib/requestJson';

interface RecordNoticeFormProps<T> {
  /** Where to POST the notice, multipart. */
  url: string;
  kinds: KindOption[];
  /** Today in the contracts zone, the default for the day it was given. */
  today?: string | undefined;
  onSaved: (payload: T) => void;
  onCancel: () => void;
}

const MAX_BYTES = 50 * 1024 * 1024;

const KIND_HELP: Record<string, string> = {
  termination: 'The contract ends on the effective date.',
  non_renewal_notice: 'An auto-renewing contract stops at the end of the term the notice falls in.',
  notice: 'Kept in the history; it changes no term.',
};

function FieldError({ message }: { message: string | undefined }) {
  return message ? <p className='text-destructive text-sm'>{message}</p> : null;
}

/**
 * Record a notice that was given — by letter, by email — but never signed here: a termination, a
 * non-renewal notice or any other notice, with the day it takes effect and why. It is shown as
 * "Recorded — not signed", never as signed here.
 */
export default function RecordNoticeForm<T>({ url, kinds, today, onSaved, onCancel }: RecordNoticeFormProps<T>) {
  const [kind, setKind] = useState<string>(kinds[0]?.value ?? 'termination');
  const [effectiveDate, setEffectiveDate] = useState('');
  const [givenDate, setGivenDate] = useState(today ?? '');
  const [reason, setReason] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<RequestError | null>(null);
  const id = useId();

  async function submit(event: FormEvent<HTMLFormElement>): Promise<void> {
    event.preventDefault();
    setError(null);

    if (file && file.size > MAX_BYTES) {
      setError(new RequestError('The PDF is over the 50 MB limit.', 422, 'validation_failed', { file: ['The PDF is over the 50 MB limit.'] }));

      return;
    }

    const body = new FormData();
    body.append('kind', kind);
    body.append('effective_date', effectiveDate);
    body.append('reason', reason.trim());

    if (givenDate !== '') body.append('given_date', givenDate);
    if (file) body.append('file', file);

    setSaving(true);

    try {
      onSaved(await requestJson<T>(url, 'POST', body));
    } catch (failure) {
      setError(failure instanceof RequestError ? failure : new RequestError('The notice could not be recorded.', 0));
    } finally {
      setSaving(false);
    }
  }

  const fieldError = (field: string): string | undefined =>
    error?.forField(field) ?? (field === 'effective_date' ? error?.forField('termination_effective_date') : undefined);

  return (
    <form aria-label='Record a notice' className='grid gap-4 rounded-lg border p-4' onSubmit={(event) => void submit(event)}>
      <p className='text-muted-foreground text-sm'>
        For a notice given outside this service. It is recorded as “Recorded — not signed”, with the reason you give, and
        the contract’s dates and status follow from it.
      </p>

      <div className='grid gap-4 sm:grid-cols-3'>
        <div className='grid gap-1'>
          <label htmlFor={`${id}-kind`} className='text-sm font-medium'>
            Notice
          </label>
          <select
            id={`${id}-kind`}
            value={kind}
            className='border-input h-9 rounded-md border bg-transparent px-3 text-sm'
            onChange={(event) => setKind(event.target.value)}
          >
            {kinds.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
          {KIND_HELP[kind] ? <p className='text-muted-foreground text-xs'>{KIND_HELP[kind]}</p> : null}
          <FieldError message={fieldError('kind')} />
        </div>

        <div className='grid gap-1'>
          <label htmlFor={`${id}-effective`} className='text-sm font-medium'>
            Takes effect
          </label>
          <Input
            id={`${id}-effective`}
            type='date'
            required
            value={effectiveDate}
            aria-invalid={fieldError('effective_date') ? true : undefined}
            onChange={(event) => setEffectiveDate(event.target.value)}
          />
          <FieldError message={fieldError('effective_date')} />
        </div>

        <div className='grid gap-1'>
          <label htmlFor={`${id}-given`} className='text-sm font-medium'>
            Given on
          </label>
          <Input
            id={`${id}-given`}
            type='date'
            value={givenDate}
            aria-invalid={fieldError('given_date') ? true : undefined}
            onChange={(event) => setGivenDate(event.target.value)}
          />
          <FieldError message={fieldError('given_date')} />
        </div>
      </div>

      <div className='grid gap-1'>
        <label htmlFor={`${id}-reason`} className='text-sm font-medium'>
          Reason
        </label>
        <Textarea
          id={`${id}-reason`}
          value={reason}
          required
          maxLength={1000}
          placeholder='For example: termination for convenience, letter of 30 June'
          onChange={(event) => setReason(event.target.value)}
        />
        <FieldError message={fieldError('reason')} />
      </div>

      <div className='grid gap-1'>
        <label htmlFor={`${id}-file`} className='text-sm font-medium'>
          The letter (PDF, optional)
        </label>
        <Input id={`${id}-file`} type='file' accept='application/pdf,.pdf' onChange={(event) => setFile(event.target.files?.[0] ?? null)} />
        <FieldError message={fieldError('file')} />
      </div>

      {error ? (
        <Alert variant='destructive'>
          <AlertDescription>{error.message}</AlertDescription>
        </Alert>
      ) : null}

      <div className='flex gap-2'>
        <Button type='submit' disabled={saving}>
          {saving ? 'Recording…' : 'Record notice'}
        </Button>
        <Button type='button' variant='outline' onClick={onCancel} disabled={saving}>
          Cancel
        </Button>
      </div>
    </form>
  );
}

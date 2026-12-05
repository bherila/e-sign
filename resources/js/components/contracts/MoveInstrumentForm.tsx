import { type FormEvent, useId, useState } from 'react';

import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { type ContractInstrument, kindLabel } from '@/contracts/model';
import { RequestError, requestJson } from '@/lib/requestJson';

interface MoveInstrumentFormProps<T> {
  instrument: ContractInstrument;
  /** Where to POST `{to_contract, reason}`. */
  url: string;
  onMoved: (payload: T) => void;
  onCancel: () => void;
}

function FieldError({ message }: { message: string | undefined }) {
  return message ? <p className='text-destructive text-sm'>{message}</p> : null;
}

/**
 * Move one document to another contract in this workspace, named by its reference or id, with
 * the reason. The document takes the terms it set with it; the move stays in both histories.
 */
export default function MoveInstrumentForm<T>({ instrument, url, onMoved, onCancel }: MoveInstrumentFormProps<T>) {
  const [target, setTarget] = useState('');
  const [reason, setReason] = useState('');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<RequestError | null>(null);
  const id = useId();
  const name = `${kindLabel(instrument.kind).toLowerCase()} (#${instrument.sequence})`;

  async function submit(event: FormEvent<HTMLFormElement>): Promise<void> {
    event.preventDefault();
    setError(null);
    setSaving(true);

    try {
      onMoved(await requestJson<T>(url, 'POST', { to_contract: target.trim(), reason: reason.trim() }));
    } catch (failure) {
      setError(failure instanceof RequestError ? failure : new RequestError('The document could not be moved.', 0));
    } finally {
      setSaving(false);
    }
  }

  const targetError = error?.forField('to_contract') ?? error?.forField('to_contract_id') ?? error?.forField('to_contract_reference');

  return (
    <form aria-label={`Move the ${name}`} className='grid gap-4 rounded-lg border p-4' onSubmit={(event) => void submit(event)}>
      <p className='text-muted-foreground text-sm'>
        Move the {name} to another contract. It takes the terms it set with it, both contracts are worked out again, and
        the move stays in both histories. A contract under legal hold keeps its documents where they are.
      </p>

      <div className='grid gap-1'>
        <label htmlFor={`${id}-target`} className='text-sm font-medium'>
          Contract to move it to
        </label>
        <Input
          id={`${id}-target`}
          value={target}
          required
          maxLength={191}
          placeholder='Its reference, or its id'
          aria-invalid={targetError ? true : undefined}
          onChange={(event) => setTarget(event.target.value)}
        />
        <FieldError message={targetError} />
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
          placeholder='For example: filed under the wrong customer'
          onChange={(event) => setReason(event.target.value)}
        />
        <FieldError message={error?.forField('reason')} />
      </div>

      {error ? (
        <Alert variant='destructive'>
          <AlertDescription>{error.message}</AlertDescription>
        </Alert>
      ) : null}

      <div className='flex gap-2'>
        <Button type='submit' disabled={saving}>
          {saving ? 'Moving…' : 'Move document'}
        </Button>
        <Button type='button' variant='outline' onClick={onCancel} disabled={saving}>
          Cancel
        </Button>
      </div>
    </form>
  );
}

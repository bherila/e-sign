import { Trash2 } from 'lucide-react';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { DESIGNATION_OPTIONS, newParty, type Party } from '@/parties/parties';
import type { RecipientDesignation } from '@/schema/fieldSchema';

interface PartiesEditorProps {
  parties: Party[];
  onChange: (parties: Party[]) => void;
  /** Show name and email inputs (an agreement), or roles only (a template). */
  withContacts: boolean;
  /** Parties whose role, designation and step are fixed, e.g. a template's own. */
  lockedIds?: ReadonlySet<string> | undefined;
  /** Whether new acting parties may be added (a template's parties are fixed for an agreement). */
  allowAddActing?: boolean | undefined;
  /** Whether people to copy may be added (not on an existing draft, which cannot gain parties). */
  allowAddCopies?: boolean | undefined;
  disabled?: boolean | undefined;
}

const selectClass =
  'border-input h-9 rounded-md border bg-transparent px-2 text-sm shadow-xs focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:opacity-50 dark:bg-input/30';

/**
 * Who an agreement is with and in what order. Each party has a role ("Buyer"), what they do
 * (sign, approve, or get a copy) and a step: parties in the same step act at the same time,
 * later steps wait for earlier ones. Copies have no step; they receive the completed agreement.
 */
export default function PartiesEditor({
  parties,
  onChange,
  withContacts,
  lockedIds,
  allowAddActing = true,
  allowAddCopies = true,
  disabled = false,
}: PartiesEditorProps) {
  const acting = parties.filter((party) => party.designation !== 'cc');
  const maxStep = Math.max(1, acting.length);

  function update(index: number, patch: Partial<Party>): void {
    onChange(parties.map((party, i) => (i === index ? { ...party, ...patch } : party)));
  }

  function changeDesignation(index: number, designation: RecipientDesignation): void {
    const current = parties[index];
    if (!current) return;

    if (designation === 'cc') {
      update(index, { designation, step: 0 });
    } else {
      const step = current.step > 0 ? current.step : Math.max(1, ...acting.map((party) => party.step));
      update(index, { designation, step });
    }
  }

  return (
    <div className='grid gap-3'>
      <ol className='grid gap-3'>
        {parties.map((party, index) => {
          const locked = lockedIds?.has(party.id) ?? false;
          const label = party.role.trim() || `Party ${index + 1}`;

          return (
            <li key={party.id} className='grid gap-3 rounded-lg border p-3 sm:grid-cols-[minmax(0,1fr)_auto]'>
              <fieldset className='grid gap-3 sm:grid-cols-2 lg:grid-cols-4' disabled={disabled}>
                <legend className='sr-only'>{label}</legend>
                <label className='grid gap-1 text-sm'>
                  <span className='text-muted-foreground'>Role</span>
                  <Input
                    value={party.role}
                    maxLength={128}
                    placeholder='Buyer, Seller, Witness…'
                    disabled={locked || disabled}
                    onChange={(event) => update(index, { role: event.target.value })}
                  />
                </label>
                <label className='grid gap-1 text-sm'>
                  <span className='text-muted-foreground'>Does what</span>
                  <select
                    className={selectClass}
                    value={party.designation}
                    disabled={locked || disabled}
                    onChange={(event) => changeDesignation(index, event.target.value as RecipientDesignation)}
                  >
                    {DESIGNATION_OPTIONS.map((option) => (
                      <option key={option.value} value={option.value}>
                        {option.label}
                      </option>
                    ))}
                  </select>
                </label>
                {party.designation !== 'cc' ? (
                  <label className='grid gap-1 text-sm'>
                    <span className='text-muted-foreground'>Step</span>
                    <select
                      className={selectClass}
                      value={party.step}
                      disabled={locked || disabled}
                      onChange={(event) => update(index, { step: Number(event.target.value) })}
                    >
                      {Array.from({ length: maxStep }, (_, i) => i + 1).map((step) => (
                        <option key={step} value={step}>
                          Step {step}
                        </option>
                      ))}
                    </select>
                  </label>
                ) : (
                  <p className='text-muted-foreground self-end pb-2 text-sm'>After everyone has signed</p>
                )}
                {withContacts ? (
                  <>
                    <label className='grid gap-1 text-sm sm:col-start-1'>
                      <span className='text-muted-foreground'>Name</span>
                      <Input
                        value={party.name}
                        maxLength={255}
                        autoComplete='off'
                        onChange={(event) => update(index, { name: event.target.value })}
                      />
                    </label>
                    <label className='grid gap-1 text-sm sm:col-span-2'>
                      <span className='text-muted-foreground'>Email</span>
                      <Input
                        type='email'
                        value={party.email}
                        maxLength={255}
                        autoComplete='off'
                        onChange={(event) => update(index, { email: event.target.value })}
                      />
                    </label>
                  </>
                ) : null}
              </fieldset>
              {!locked ? (
                <Button
                  type='button'
                  variant='ghost'
                  size='icon'
                  className='self-start'
                  aria-label={`Remove ${label}`}
                  disabled={disabled || parties.length <= 1}
                  onClick={() => onChange(parties.filter((_, i) => i !== index))}
                >
                  <Trash2 className='h-4 w-4' aria-hidden='true' />
                </Button>
              ) : null}
            </li>
          );
        })}
      </ol>
      <div className='flex flex-wrap gap-2'>
        {allowAddActing ? (
          <>
            <Button type='button' variant='outline' size='sm' disabled={disabled} onClick={() => onChange([...parties, newParty(parties)])}>
              Add signer
            </Button>
            <Button
              type='button'
              variant='outline'
              size='sm'
              disabled={disabled}
              onClick={() => onChange([...parties, newParty(parties, 'approver')])}
            >
              Add approver
            </Button>
          </>
        ) : null}
        {allowAddCopies ? (
          <Button type='button' variant='outline' size='sm' disabled={disabled} onClick={() => onChange([...parties, newParty(parties, 'cc')])}>
            Add someone to copy
          </Button>
        ) : null}
      </div>
      <p className='text-muted-foreground text-xs'>
        Parties in the same step are asked at the same time. A later step is asked once everyone in the earlier steps has
        finished.
      </p>
    </div>
  );
}

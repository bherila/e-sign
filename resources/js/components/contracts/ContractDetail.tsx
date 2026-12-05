import { useState } from 'react';

import { formatDate } from '@/agreements/model';
import ContractHistory from '@/components/contracts/ContractHistory';
import ContractStatusBadge from '@/components/contracts/ContractStatusBadge';
import InstrumentTermsForm from '@/components/contracts/InstrumentTermsForm';
import MoveInstrumentForm from '@/components/contracts/MoveInstrumentForm';
import RecordNoticeForm from '@/components/contracts/RecordNoticeForm';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
  calendarDayOf,
  type ContractDetail as ContractDetailShape,
  type ContractInstrument,
  counterpartyLabel,
  flagLabel,
  formatCalendarDate,
  formatTermValue,
  hasStatedDates,
  inForceEntry,
  kindLabel,
  type KindOption,
  TERM_FIELDS,
  type TermEntry,
  termLabel,
  verificationLabel,
} from '@/contracts/model';

export interface ContractPayload {
  workspace: { publicId: string; name: string };
  contract: ContractDetailShape;
  /**
   * Per instrument id: the agreement it was signed as, or an imported document's PDF
   * (`download`), or null when there is none to open.
   */
  sources: Record<string, { url: string; title: string; download?: boolean } | null>;
  listUrl: string;
  /** Where to import another document into this contract; null for a read-only role. */
  importUrl?: string | null;
  /** Where to record terms, with `__INSTRUMENT__` for the instrument id; null for a read-only role. */
  termsUrlTemplate?: string | null;
  /** Where to record a notice given without a signature; null for a read-only role. */
  noticeUrl?: string | null;
  /** Where to move a document, with `__INSTRUMENT__` for the instrument id; null for a read-only role. */
  moveUrlTemplate?: string | null;
  /** The new-agreement page with this contract chosen; null for a role that cannot write contracts. */
  sendUrl?: string | null;
  /** This contract's history, a page at a time. */
  historyUrl?: string | null;
  /** The notices that can be recorded, and the kinds an agreement can be sent as. */
  recordableKinds?: KindOption[];
  sendableKinds?: KindOption[];
  /** After a move: the contract the document went to. */
  movedTo?: { id: string; title: string; url: string } | null;
  /** Today's date in the contracts zone, the zone itself, and the "expiring" lead time. */
  today?: string;
  timezone?: string;
  leadDays?: number;
}

interface ContractDetailProps {
  payload: ContractPayload;
}

function InstrumentSource({ instrument, link }: { instrument: ContractInstrument; link: ContractPayload['sources'][string] }) {
  if (instrument.source === 'recorded') {
    return (
      <span className='grid gap-1'>
        <span>
          <span className='font-medium'>{instrument.source_label ?? 'Recorded — not signed'}</span>
          {link ? (
            <>
              {': '}
              <a href={link.url} className='underline underline-offset-4' download>
                {link.title}
              </a>
            </>
          ) : instrument.imported_record?.bytes_purged_at ? (
            ' (retention removed the letter; its record remains)'
          ) : null}
        </span>
        {instrument.note ? <span className='italic'>“{instrument.note}”</span> : null}
      </span>
    );
  }

  if (instrument.source === 'imported') {
    const record = instrument.imported_record ?? null;
    const label = record?.label ?? instrument.source_label ?? 'Imported — not executed here';

    return (
      <span className='grid gap-1'>
        <span>
          <span className='font-medium'>{label}</span>
          {link ? (
            <>
              {': '}
              <a href={link.url} className='underline underline-offset-4' download>
                {link.title}
              </a>
            </>
          ) : record?.bytes_purged_at ? (
            ' (retention removed the document; its record remains)'
          ) : null}
        </span>
        {record ? (
          <span>
            {verificationLabel(record.verification)}
            {' · '}Signatures in the PDF not validated{' · '}From {record.source.system} ({record.source.id})
          </span>
        ) : null}
        {record?.note ? <span className='italic'>“{record.note}”</span> : null}
      </span>
    );
  }

  const note = instrument.note ? <span className='block italic'>“{instrument.note}”</span> : null;

  if (link) {
    return (
      <span>
        Signed here:{' '}
        <a href={link.url} className='underline underline-offset-4'>
          {link.title}
        </a>
        {note}
      </span>
    );
  }

  return (
    <span>
      Signed here (the agreement is no longer available)
      {note}
    </span>
  );
}

function instrumentName(contract: ContractDetailShape, instrumentId: string | null): string {
  const instrument = contract.instruments.find((candidate) => candidate.id === instrumentId);

  return instrument ? `${kindLabel(instrument.kind)} (#${instrument.sequence})` : 'an instrument';
}

function hasAnyTerms(contract: ContractDetailShape): boolean {
  return TERM_FIELDS.some((field) => contract.terms?.[field]?.instrument_id);
}

/** What the dates mean right now, in a sentence or two. */
function Outlook({ contract }: { contract: ContractDetailShape }) {
  const lines: string[] = [];

  if (contract.status === 'pending' && contract.effective_date) {
    lines.push(`Takes effect on ${formatCalendarDate(contract.effective_date)}.`);
  }

  if (contract.terminates_on && contract.status !== 'terminated') {
    lines.push(`Terminates on ${formatCalendarDate(contract.terminates_on)}.`);
  } else if (contract.ends_on && contract.status !== 'expired' && contract.status !== 'terminated') {
    lines.push(`Ends on ${formatCalendarDate(contract.ends_on)} unless it is renewed.`);
  } else if (contract.current_term_end && contract.status !== 'expired' && contract.status !== 'terminated') {
    lines.push(`The current term ends on ${formatCalendarDate(contract.current_term_end)} and renews automatically.`);
  }

  if (contract.notice_deadline) {
    lines.push(`Notice of non-renewal is due by ${formatCalendarDate(contract.notice_deadline)}.`);
  }

  if (lines.length === 0) return null;

  return <p className='text-sm'>{lines.join(' ')}</p>;
}

function TermHistory({ contract, entries }: { contract: ContractDetailShape; entries: TermEntry[] }) {
  // Newest first; entries written by one save share a change id and are shown together.
  const changes: { id: string; entries: TermEntry[] }[] = [];

  for (const entry of [...entries].reverse()) {
    const last = changes[changes.length - 1];

    if (last && last.id === entry.change_id) {
      last.entries.push(entry);
    } else {
      changes.push({ id: entry.change_id, entries: [entry] });
    }
  }

  return (
    <ol className='divide-y rounded-lg border'>
      {changes.map((change) => {
        const first = change.entries[0];

        if (!first) return null;

        return (
          <li key={change.id} className='grid gap-1 px-4 py-3 text-sm'>
            <p>
              <span className='font-medium'>{first.set_by.label ?? first.set_by.type}</span>
              {' on '}
              {instrumentName(contract, first.instrument_id)}
              {' · '}
              <time dateTime={first.set_at}>{formatDate(first.set_at, true)}</time>
            </p>
            <ul className='text-muted-foreground'>
              {change.entries.map((entry) => (
                <li key={entry.id}>
                  {termLabel(entry.field)}: {formatTermValue(entry.field, entry.value)}
                  {entry.source === 'field_value' && entry.source_field_id ? ` (from field ${entry.source_field_id})` : ''}
                </li>
              ))}
            </ul>
            {first.note ? <p className='italic'>“{first.note}”</p> : null}
          </li>
        );
      })}
    </ol>
  );
}

/**
 * One contract: who it is with, where it stands and why, its terms and who set them, its
 * documents in order, each saying where it came from, and everything that has happened to it.
 * Someone who may write contracts can also record terms, record a notice, move a document, and
 * start an agreement to send against it.
 */
export default function ContractDetail({ payload: initial }: ContractDetailProps) {
  const [payload, setPayload] = useState(initial);
  const [editing, setEditing] = useState<string | null>(null);
  const [moving, setMoving] = useState<string | null>(null);
  const [recording, setRecording] = useState(false);
  const [version, setVersion] = useState(0);
  const { contract, sources } = payload;
  const termsUrlTemplate = payload.termsUrlTemplate ?? null;
  const moveUrlTemplate = payload.moveUrlTemplate ?? null;
  const noticeUrl = payload.noticeUrl ?? null;
  const history = contract.term_history ?? [];

  function changed(next: ContractPayload): void {
    setPayload(next);
    setVersion((current) => current + 1);
  }

  return (
    <div className='grid gap-8'>
      <div className='grid gap-3'>
        <p className='text-sm'>
          <a href={payload.listUrl} className='underline underline-offset-4'>
            Contracts
          </a>
        </p>
        <div className='min-w-0'>
          <h1 className='text-2xl font-semibold tracking-tight break-words'>{contract.title}</h1>
          <div className='text-muted-foreground mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm'>
            <ContractStatusBadge status={contract.status} />
            {contract.reference ? <span>Ref. {contract.reference}</span> : null}
            {contract.created_at ? (
              <span>
                Recorded <time dateTime={contract.created_at}>{formatDate(contract.created_at, true)}</time>
              </span>
            ) : null}
            {contract.ended_at ? (
              <span>
                Ended <time dateTime={contract.ended_at}>{formatCalendarDate(contract.ended_at.slice(0, 10))}</time>
              </span>
            ) : null}
          </div>
        </div>
      </div>

      {payload.movedTo ? (
        <Alert>
          <AlertTitle>Document moved</AlertTitle>
          <AlertDescription>
            <p>
              It is now in{' '}
              <a href={payload.movedTo.url} className='underline underline-offset-4'>
                {payload.movedTo.title}
              </a>
              . The move is in both contracts’ histories.
            </p>
          </AlertDescription>
        </Alert>
      ) : null}

      {contract.legal_hold ? (
        <Alert>
          <AlertTitle>Under legal hold</AlertTitle>
          <AlertDescription>
            No document in this contract will be deleted while the hold is in place, and none can be moved into or out of it.
          </AlertDescription>
        </Alert>
      ) : null}

      {contract.flags.length > 0 ? (
        <Alert variant='destructive'>
          <AlertTitle>This history needs a look</AlertTitle>
          <AlertDescription>
            <ul className='grid gap-1'>
              {contract.flags.map((flag) => (
                <li key={flag.flag}>
                  {flagLabel(flag.flag)}
                  {flag.reason ? `: ${flag.reason}` : ''}
                </li>
              ))}
            </ul>
          </AlertDescription>
        </Alert>
      ) : null}

      <section aria-labelledby='terms-heading' className='grid gap-3'>
        <h2 id='terms-heading' className='text-lg font-semibold'>
          Terms
        </h2>
        {hasAnyTerms(contract) ? (
          <>
            <Outlook contract={contract} />
            <dl className='grid gap-x-6 gap-y-2 rounded-lg border px-4 py-3 text-sm sm:grid-cols-[max-content_1fr]'>
              {TERM_FIELDS.map((field) => {
                const term = contract.terms?.[field];
                const fromFields = inForceEntry(history, field, term?.instrument_id ?? null)?.source === 'field_value';

                return (
                  <div key={field} className='contents'>
                    <dt className='font-medium'>{termLabel(field)}</dt>
                    <dd>
                      {term?.instrument_id ? formatTermValue(field, term.value) : 'Not set'}
                      {term?.instrument_id ? (
                        <span className='text-muted-foreground'>
                          {' '}
                          — from {instrumentName(contract, term.instrument_id)}
                          {fromFields ? ', from signed field values' : ''}
                        </span>
                      ) : null}
                    </dd>
                  </div>
                );
              })}
            </dl>
            {payload.timezone ? (
              <p className='text-muted-foreground text-xs'>
                Status is worked out from these terms each day, in {payload.timezone}
                {payload.leadDays !== undefined ? `; it reads Expiring ${payload.leadDays} days ahead` : ''}.
              </p>
            ) : null}
          </>
        ) : (
          <p className='text-muted-foreground text-sm'>
            No terms recorded yet. Until they are, nothing is known that would end this contract, so it stays Active.
            {termsUrlTemplate ? ' Record them from the document that sets them, below.' : ''}
          </p>
        )}
      </section>

      <section aria-labelledby='counterparties-heading' className='grid gap-3'>
        <h2 id='counterparties-heading' className='text-lg font-semibold'>
          Counterparties
        </h2>
        {contract.counterparties.length === 0 ? (
          <p className='text-muted-foreground text-sm'>No counterparties recorded.</p>
        ) : (
          <ul className='divide-y rounded-lg border'>
            {contract.counterparties.map((party, index) => (
              <li key={`${party.email ?? ''}-${index}`} className='px-4 py-3 text-sm'>
                {counterpartyLabel(party)}
              </li>
            ))}
          </ul>
        )}
      </section>

      <section aria-labelledby='instruments-heading' className='grid gap-3'>
        <div className='flex flex-wrap items-center justify-between gap-2'>
          <h2 id='instruments-heading' className='text-lg font-semibold'>
            Documents
          </h2>
          <div className='flex flex-wrap gap-2'>
            {payload.sendUrl ? (
              <Button asChild variant='outline' size='sm'>
                <a href={payload.sendUrl}>Send an agreement against this contract</a>
              </Button>
            ) : null}
            {noticeUrl && !recording ? (
              <Button type='button' variant='outline' size='sm' onClick={() => setRecording(true)}>
                Record a notice
              </Button>
            ) : null}
            {payload.importUrl ? (
              <Button asChild variant='outline' size='sm'>
                <a href={payload.importUrl}>Import a document</a>
              </Button>
            ) : null}
          </div>
        </div>
        {noticeUrl && recording ? (
          <RecordNoticeForm<ContractPayload>
            url={noticeUrl}
            kinds={payload.recordableKinds ?? []}
            today={payload.today}
            onSaved={(next) => {
              changed({ ...next, movedTo: null });
              setRecording(false);
            }}
            onCancel={() => setRecording(false)}
          />
        ) : null}
        {contract.instruments.length === 0 ? (
          <p className='text-muted-foreground text-sm'>
            No documents are on file: every document was moved to another contract. The contract and its history are kept.
          </p>
        ) : null}
        <ol className='divide-y rounded-lg border empty:hidden'>
          {contract.instruments.map((instrument) => {
            const carried = TERM_FIELDS.filter((field) => instrument.terms && field in instrument.terms);

            return (
              <li key={instrument.id} className='grid gap-2 px-4 py-3 text-sm'>
                <div className='flex flex-wrap items-start justify-between gap-2'>
                  <div className='grid gap-1'>
                    <p className='font-medium'>
                      {kindLabel(instrument.kind)}
                      {instrument.restates ? ' (restates all earlier terms)' : ''}
                    </p>
                    <div className='text-muted-foreground'>
                      <InstrumentSource instrument={instrument} link={sources[instrument.id] ?? null} />
                    </div>
                    <p className='text-muted-foreground'>
                      {instrument.executed_at ? (
                        <>
                          Executed{' '}
                          <time dateTime={instrument.executed_at}>
                            {/* An imported or recorded date is a calendar day; one signed here is an instant. */}
                            {hasStatedDates(instrument)
                              ? calendarDayOf(instrument.executed_at)
                              : formatDate(instrument.executed_at, true)}
                          </time>
                        </>
                      ) : (
                        'Execution date not recorded'
                      )}
                      {instrument.effective_at ? (
                        <>
                          {' · Effective '}
                          <time dateTime={instrument.effective_at}>
                            {/* An effective date is always a calendar day, whatever the source. */}
                            {calendarDayOf(instrument.effective_at)}
                          </time>
                        </>
                      ) : null}
                    </p>
                    {carried.length > 0 ? (
                      <p className='text-muted-foreground'>
                        Sets:{' '}
                        {carried
                          .map((field) => `${termLabel(field)} ${formatTermValue(field, instrument.terms?.[field])}`)
                          .join(' · ')}
                      </p>
                    ) : null}
                  </div>
                  <div className='flex flex-wrap gap-2'>
                    {termsUrlTemplate && editing !== instrument.id ? (
                      <Button
                        type='button'
                        variant='outline'
                        size='sm'
                        onClick={() => {
                          setEditing(instrument.id);
                          setMoving(null);
                        }}
                      >
                        Edit terms
                      </Button>
                    ) : null}
                    {moveUrlTemplate && moving !== instrument.id ? (
                      <Button
                        type='button'
                        variant='outline'
                        size='sm'
                        aria-label={`Move the ${kindLabel(instrument.kind).toLowerCase()} (#${instrument.sequence})`}
                        onClick={() => {
                          setMoving(instrument.id);
                          setEditing(null);
                        }}
                      >
                        Move
                      </Button>
                    ) : null}
                  </div>
                </div>
                {termsUrlTemplate && editing === instrument.id ? (
                  <InstrumentTermsForm<ContractPayload>
                    instrument={instrument}
                    url={termsUrlTemplate.replace('__INSTRUMENT__', encodeURIComponent(instrument.id))}
                    onSaved={(next) => {
                      changed({ ...next, movedTo: null });
                      setEditing(null);
                    }}
                    onCancel={() => setEditing(null)}
                  />
                ) : null}
                {moveUrlTemplate && moving === instrument.id ? (
                  <MoveInstrumentForm<ContractPayload>
                    instrument={instrument}
                    url={moveUrlTemplate.replace('__INSTRUMENT__', encodeURIComponent(instrument.id))}
                    onMoved={(next) => {
                      changed(next);
                      setMoving(null);
                    }}
                    onCancel={() => setMoving(null)}
                  />
                ) : null}
              </li>
            );
          })}
        </ol>
      </section>

      {history.length > 0 ? (
        <section aria-labelledby='term-history-heading' className='grid gap-3'>
          <h2 id='term-history-heading' className='text-lg font-semibold'>
            Term history
          </h2>
          <TermHistory contract={contract} entries={history} />
        </section>
      ) : null}

      {payload.historyUrl ? (
        <section aria-labelledby='history-heading' className='grid gap-3'>
          <h2 id='history-heading' className='text-lg font-semibold'>
            History
          </h2>
          <ContractHistory url={payload.historyUrl} version={version} />
        </section>
      ) : null}
    </div>
  );
}

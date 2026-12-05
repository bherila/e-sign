import { useCallback, useEffect, useId, useRef, useState } from 'react';

import { formatDate, type Page } from '@/agreements/model';
import ContractStatusBadge from '@/components/contracts/ContractStatusBadge';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { type ContractSummary, counterpartiesSummary, formatCalendarDate } from '@/contracts/model';
import { RequestError, requestJson } from '@/lib/requestJson';

export interface ContractListPage {
  workspace: { publicId: string; name: string };
  listUrl: string;
  /** With `__ID__` where the contract id goes. */
  detailUrlTemplate: string;
  statuses: { value: string; label: string }[];
  /**
   * "Expiring soon": the `expiring_before` date that covers the lead time from today, in the
   * contracts zone. Absent on a server that predates terms.
   */
  expiringSoonBefore?: string;
  leadDays?: number;
  /** The import form; null for a role that may not import (the auditor). */
  importUrl?: string | null;
}

/** The chip that filters on dates rather than on a status. */
const EXPIRING_SOON = '__expiring_soon__';

interface ContractListProps {
  page: ContractListPage;
}

interface Filters {
  status: string;
  counterparty: string;
  reference: string;
}

function readFiltersFromUrl(statuses: ContractListPage['statuses']): Filters {
  try {
    const params = new URLSearchParams(window.location.search);
    const status = params.get('status') ?? '';

    if (params.get('expiring_before')) {
      return {
        status: EXPIRING_SOON,
        counterparty: params.get('counterparty') ?? '',
        reference: params.get('reference') ?? '',
      };
    }

    return {
      status: statuses.some((candidate) => candidate.value === status) ? status : '',
      counterparty: params.get('counterparty') ?? '',
      reference: params.get('reference') ?? '',
    };
  } catch {
    return { status: '', counterparty: '', reference: '' };
  }
}

/** The one date that matters next for a row, if any. */
function NextDate({ row }: { row: ContractSummary }) {
  let text: string | null = null;

  if (row.status === 'terminated' || row.status === 'expired') {
    text = row.ended_at ? `Ended ${formatCalendarDate(row.ended_at.slice(0, 10))}` : null;
  } else if (row.terminates_on) {
    text = `Terminates ${formatCalendarDate(row.terminates_on)}`;
  } else if (row.notice_deadline && row.status === 'expiring') {
    text = `Notice by ${formatCalendarDate(row.notice_deadline)}`;
  } else if (row.ends_on) {
    text = `Ends ${formatCalendarDate(row.ends_on)}`;
  } else if (row.status === 'pending' && row.effective_date) {
    text = `Starts ${formatCalendarDate(row.effective_date)}`;
  }

  return text ? <p className='text-muted-foreground text-sm whitespace-nowrap'>{text}</p> : null;
}

/**
 * A workspace's contracts, newest first: what each is, who it is with, and where it stands.
 * The rows are the native API's own contract resources, fetched from the signed-in route that
 * calls the same catalog.
 */
export default function ContractList({ page }: ContractListProps) {
  const initial = readFiltersFromUrl(page.statuses);
  const [status, setStatus] = useState(initial.status);
  const [counterparty, setCounterparty] = useState(initial.counterparty);
  const [reference, setReference] = useState(initial.reference);
  const [applied, setApplied] = useState<Filters>(initial);
  const [rows, setRows] = useState<ContractSummary[]>([]);
  const [nextCursor, setNextCursor] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadingMore, setLoadingMore] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const counterpartyId = useId();
  const referenceId = useId();
  const requestSeq = useRef(0);

  const filters: Filters = { ...applied, status };
  const filtered = filters.status !== '' || filters.counterparty.trim() !== '' || filters.reference.trim() !== '';

  const urlFor = useCallback(
    (cursor: string | null): string => {
      const params = new URLSearchParams();

      if (status === EXPIRING_SOON && page.expiringSoonBefore) {
        params.set('expiring_before', page.expiringSoonBefore);
      } else if (status !== '' && status !== EXPIRING_SOON) {
        params.set('status', status);
      }
      if (applied.counterparty.trim() !== '') params.set('counterparty', applied.counterparty.trim());
      if (applied.reference.trim() !== '') params.set('reference', applied.reference.trim());
      if (cursor) params.set('cursor', cursor);

      const search = params.toString();

      return search === '' ? page.listUrl : `${page.listUrl}?${search}`;
    },
    [status, applied, page.listUrl, page.expiringSoonBefore],
  );

  useEffect(() => {
    const seq = ++requestSeq.current;
    setLoading(true);
    // A "Show more" still in flight belongs to the old filters: its answer is dropped by the
    // sequence check, so nothing else would ever clear its loading state.
    setLoadingMore(false);
    setError(null);

    requestJson<Page<ContractSummary>>(urlFor(null))
      .then((result) => {
        if (seq !== requestSeq.current) return;
        setRows(result.data);
        setNextCursor(result.meta.next_cursor);
      })
      .catch((failure: unknown) => {
        if (seq !== requestSeq.current) return;
        setRows([]);
        setNextCursor(null);
        setError(failure instanceof RequestError ? failure.message : 'The contracts could not be loaded.');
      })
      .finally(() => {
        if (seq === requestSeq.current) setLoading(false);
      });

    // Keep the filters in the address bar so a reload or a shared link shows the same list.
    try {
      const search = new URL(urlFor(null), window.location.origin).search;
      window.history.replaceState(null, '', search === '' ? window.location.pathname : search);
    } catch {
      // History is a convenience; the list works without it.
    }
  }, [urlFor]);

  async function loadMore(): Promise<void> {
    if (!nextCursor) return;

    // A filter may change while this page loads; a late answer for the old one must not be
    // appended to the new one's rows.
    const seq = requestSeq.current;
    setLoadingMore(true);

    try {
      const result = await requestJson<Page<ContractSummary>>(urlFor(nextCursor));
      if (seq !== requestSeq.current) return;
      setRows((current) => [...current, ...result.data]);
      setNextCursor(result.meta.next_cursor);
    } catch (failure) {
      if (seq !== requestSeq.current) return;
      setError(failure instanceof RequestError ? failure.message : 'More contracts could not be loaded.');
    } finally {
      if (seq === requestSeq.current) setLoadingMore(false);
    }
  }

  const choices = [
    { value: '', label: 'All' },
    ...(page.expiringSoonBefore ? [{ value: EXPIRING_SOON, label: 'Expiring soon' }] : []),
    ...page.statuses,
  ];

  return (
    <div className='grid gap-6'>
      <div className='flex flex-wrap items-start justify-between gap-3'>
        <div>
          <h1 className='text-2xl font-semibold tracking-tight'>Contracts</h1>
          <p className='text-muted-foreground mt-1 text-sm'>
            Every agreement {page.workspace.name} has executed, as an ongoing relationship with its history.
          </p>
        </div>
        {page.importUrl ? (
          <Button asChild variant='outline'>
            <a href={page.importUrl}>Import a signed document</a>
          </Button>
        ) : null}
      </div>

      <div className='flex flex-wrap items-end justify-between gap-3'>
        <div role='group' aria-label='Status' className='flex flex-wrap gap-2'>
          {choices.map((choice) => (
            <button
              key={choice.value === '' ? 'all' : choice.value}
              type='button'
              aria-pressed={status === choice.value}
              onClick={() => setStatus(choice.value)}
              className={`min-h-9 rounded-full border px-3 text-sm ${
                status === choice.value
                  ? 'border-gray-900 bg-gray-900 text-white dark:border-gray-100 dark:bg-gray-100 dark:text-gray-900'
                  : 'border-gray-300 hover:bg-gray-50 dark:border-gray-600 dark:hover:bg-gray-800'
              }`}
            >
              {choice.label}
            </button>
          ))}
        </div>
        <form
          role='search'
          className='flex flex-wrap items-end gap-2'
          onSubmit={(event) => {
            event.preventDefault();
            setApplied({ status, counterparty, reference });
          }}
        >
          <div className='grid gap-1'>
            <label htmlFor={counterpartyId} className='text-sm font-medium'>
              Counterparty
            </label>
            <Input
              id={counterpartyId}
              type='search'
              value={counterparty}
              maxLength={100}
              placeholder='Name or email'
              className='w-56'
              onChange={(event) => setCounterparty(event.target.value)}
            />
          </div>
          <div className='grid gap-1'>
            <label htmlFor={referenceId} className='text-sm font-medium'>
              Reference
            </label>
            <Input
              id={referenceId}
              type='search'
              value={reference}
              maxLength={191}
              placeholder='Exact reference'
              className='w-40'
              onChange={(event) => setReference(event.target.value)}
            />
          </div>
          <Button type='submit' variant='outline'>
            Search
          </Button>
        </form>
      </div>

      {error ? (
        <Alert variant='destructive'>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      ) : null}

      <div aria-live='polite' aria-busy={loading}>
        {loading ? (
          <p className='text-muted-foreground py-8 text-sm'>Loading contracts…</p>
        ) : rows.length === 0 && !error ? (
          <div className='rounded-lg border border-dashed px-6 py-10 text-center'>
            <p className='font-medium'>{filtered ? 'No contracts match these filters.' : 'No contracts yet.'}</p>
            {status === EXPIRING_SOON ? (
              <p className='text-muted-foreground mt-1 text-sm'>
                Nothing ends, and no notice is due, in the next {page.leadDays ?? 30} days.
              </p>
            ) : null}
            {filtered ? null : (
              <p className='text-muted-foreground mt-1 text-sm'>
                An agreement becomes a contract here when everyone has signed it.
              </p>
            )}
          </div>
        ) : rows.length > 0 ? (
          <ul className='divide-y rounded-lg border'>
            {rows.map((row) => (
              <li key={row.id} className='flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3'>
                <div className='min-w-0 flex-1'>
                  <a
                    href={page.detailUrlTemplate.replace('__ID__', encodeURIComponent(row.id))}
                    className='font-medium underline-offset-4 hover:underline'
                  >
                    {row.title}
                  </a>
                  <p className='text-muted-foreground truncate text-sm'>
                    {counterpartiesSummary(row.counterparties)}
                    {row.reference ? ` · Ref. ${row.reference}` : ''}
                  </p>
                </div>
                <ContractStatusBadge status={row.status} />
                <NextDate row={row} />
                <p className='text-muted-foreground w-40 text-right text-sm max-sm:w-auto max-sm:text-left'>
                  {row.instrument_count === 1 ? '1 document' : `${row.instrument_count} documents`}
                  {row.created_at ? (
                    <>
                      {' · '}
                      <time dateTime={row.created_at}>{formatDate(row.created_at)}</time>
                    </>
                  ) : null}
                </p>
              </li>
            ))}
          </ul>
        ) : null}
      </div>

      {nextCursor && !loading ? (
        <div>
          <Button type='button' variant='outline' disabled={loadingMore} onClick={() => void loadMore()}>
            {loadingMore ? 'Loading…' : 'Show more'}
          </Button>
        </div>
      ) : null}
    </div>
  );
}

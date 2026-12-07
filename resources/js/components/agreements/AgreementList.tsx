import { useCallback, useEffect, useId, useRef, useState } from 'react';

import {
  AGREEMENT_FILTERS,
  type EnvelopeSummary,
  formatDate,
  keyDate,
  type Page,
  progressSummary,
} from '@/agreements/model';
import StateBadge from '@/components/agreements/StateBadge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { RequestError, requestJson } from '@/lib/requestJson';

export interface AgreementListPage {
  workspace: { publicId: string; name: string };
  listUrl: string;
  /** With `__ID__` where the envelope id goes; null while this build has no detail page. */
  detailUrlTemplate: string | null;
  /** Null when the viewer may not create agreements, or this build cannot yet. */
  newUrl: string | null;
  /**
   * Invitations that did not reach the person being waited on, newest first. Only sent to a
   * viewer who may act on them; empty otherwise.
   */
  attention?: UndeliveredInvitation[];
  /**
   * Agents' requests to send a draft that this viewer may decide (their own agents', and for an
   * owner or administrator everyone's), oldest first. Empty for anyone else.
   */
  approvals?: PendingApproval[];
}

export interface PendingApproval {
  requestId: string;
  envelopeId: string;
  title: string;
  requestedBy: string;
  requestedAt: string;
  expiresAt: string;
  url: string;
}

export interface UndeliveredInvitation {
  envelopeId: string;
  title: string;
  recipientName: string | null;
  recipientEmail: string | null;
  state: 'bounced' | 'complained' | 'failed';
  bounceType: 'hard' | 'soft' | null;
  at: string | null;
  url: string;
}

const UNDELIVERED_LABELS: Record<UndeliveredInvitation['state'], string> = {
  bounced: 'bounced',
  complained: 'was marked as spam',
  failed: 'could not be sent',
};

function UndeliveredAlert({ rows }: { rows: UndeliveredInvitation[] }) {
  return (
    <Alert variant='destructive' data-testid='undelivered-alert'>
      <AlertTitle>
        {rows.length === 1 ? 'An invitation was not delivered' : `${rows.length} invitations were not delivered`}
      </AlertTitle>
      <AlertDescription>
        <p>The people below cannot sign until a message reaches them. Open the agreement to resend the invitation.</p>
        <ul className='mt-2 grid gap-1'>
          {rows.map((row) => (
            <li key={`${row.envelopeId}-${row.recipientEmail ?? ''}`}>
              <a href={row.url} className='font-medium underline underline-offset-4'>
                {row.title}
              </a>
              {' · '}
              {row.recipientName?.trim() || row.recipientEmail || 'A recipient'}
              {row.recipientName?.trim() && row.recipientEmail ? ` (${row.recipientEmail})` : ''}
              {' · '}
              {UNDELIVERED_LABELS[row.state] ?? row.state}
              {row.state === 'bounced' && row.bounceType === 'hard' ? ': the address does not accept mail' : ''}
              {row.at ? (
                <>
                  {' · '}
                  <time dateTime={row.at}>{formatDate(row.at, true)}</time>
                </>
              ) : null}
            </li>
          ))}
        </ul>
      </AlertDescription>
    </Alert>
  );
}

function ApprovalsAlert({ rows }: { rows: PendingApproval[] }) {
  return (
    <Alert data-testid='approvals-alert'>
      <AlertTitle>
        {rows.length === 1 ? 'An agent is waiting for your approval to send' : `${rows.length} agent requests are waiting for your approval to send`}
      </AlertTitle>
      <AlertDescription>
        <p>Nothing has been sent. Open the agreement to see exactly what would be sent, then approve or decline.</p>
        <ul className='mt-2 grid gap-1'>
          {rows.map((row) => (
            <li key={row.requestId}>
              <a href={row.url} className='font-medium underline underline-offset-4'>
                {row.title}
              </a>
              {' · '}
              {row.requestedBy}
              {' · expires '}
              <time dateTime={row.expiresAt}>{formatDate(row.expiresAt, true)}</time>
            </li>
          ))}
        </ul>
      </AlertDescription>
    </Alert>
  );
}

interface AgreementListProps {
  page: AgreementListPage;
}

function readFilterFromUrl(): { filter: string; q: string } {
  try {
    const params = new URLSearchParams(window.location.search);
    const filter = params.get('filter') ?? 'all';

    return {
      filter: AGREEMENT_FILTERS.some((candidate) => candidate.key === filter) ? filter : 'all',
      q: params.get('q') ?? '',
    };
  } catch {
    return { filter: 'all', q: '' };
  }
}

/**
 * A workspace's agreements, newest first, with filter chips and search. Each row says where
 * the agreement is and who it is waiting for. The rows are the native API's own envelope
 * summaries, fetched from the signed-in route that calls the same catalog.
 */
export default function AgreementList({ page }: AgreementListProps) {
  const initial = readFilterFromUrl();
  const [filter, setFilter] = useState(initial.filter);
  const [query, setQuery] = useState(initial.q);
  const [appliedQuery, setAppliedQuery] = useState(initial.q);
  const [rows, setRows] = useState<EnvelopeSummary[]>([]);
  const [nextCursor, setNextCursor] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadingMore, setLoadingMore] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const searchId = useId();
  const requestSeq = useRef(0);

  const urlFor = useCallback(
    (cursor: string | null): string => {
      const states = AGREEMENT_FILTERS.find((candidate) => candidate.key === filter)?.states ?? [];
      const params = new URLSearchParams();

      if (states.length > 0) params.set('state', states.join(','));
      if (appliedQuery.trim() !== '') params.set('q', appliedQuery.trim());
      if (cursor) params.set('cursor', cursor);

      const search = params.toString();

      return search === '' ? page.listUrl : `${page.listUrl}?${search}`;
    },
    [filter, appliedQuery, page.listUrl],
  );

  useEffect(() => {
    const seq = ++requestSeq.current;
    setLoading(true);
    setError(null);

    requestJson<Page<EnvelopeSummary>>(urlFor(null))
      .then((result) => {
        if (seq !== requestSeq.current) return;
        setRows(result.data);
        setNextCursor(result.meta.next_cursor);
      })
      .catch((failure: unknown) => {
        if (seq !== requestSeq.current) return;
        setRows([]);
        setNextCursor(null);
        setError(failure instanceof RequestError ? failure.message : 'The agreements could not be loaded.');
      })
      .finally(() => {
        if (seq === requestSeq.current) setLoading(false);
      });

    // Keep the filter in the address bar so a reload or a shared link shows the same list.
    try {
      const params = new URLSearchParams();
      if (filter !== 'all') params.set('filter', filter);
      if (appliedQuery.trim() !== '') params.set('q', appliedQuery.trim());
      const search = params.toString();
      window.history.replaceState(null, '', search === '' ? window.location.pathname : `?${search}`);
    } catch {
      // History is a convenience; the list works without it.
    }
  }, [urlFor, filter, appliedQuery]);

  async function loadMore(): Promise<void> {
    if (!nextCursor) return;

    // The filter or search may change while this page loads; a late answer for the old query
    // must not be appended to the new one's rows or replace its cursor.
    const seq = requestSeq.current;
    setLoadingMore(true);

    try {
      const result = await requestJson<Page<EnvelopeSummary>>(urlFor(nextCursor));
      if (seq !== requestSeq.current) return;
      setRows((current) => [...current, ...result.data]);
      setNextCursor(result.meta.next_cursor);
    } catch (failure) {
      if (seq !== requestSeq.current) return;
      setError(failure instanceof RequestError ? failure.message : 'More agreements could not be loaded.');
    } finally {
      if (seq === requestSeq.current) setLoadingMore(false);
    }
  }

  function detailUrl(id: string): string | null {
    return page.detailUrlTemplate ? page.detailUrlTemplate.replace('__ID__', encodeURIComponent(id)) : null;
  }

  const awaitingApproval = new Set((page.approvals ?? []).map((approval) => approval.envelopeId));
  const activeFilter = AGREEMENT_FILTERS.find((candidate) => candidate.key === filter) ?? AGREEMENT_FILTERS[0];

  return (
    <div className='grid gap-6'>
      <div className='flex flex-wrap items-end justify-between gap-4'>
        <div>
          <h1 className='text-2xl font-semibold tracking-tight'>Agreements</h1>
          <p className='text-muted-foreground mt-1 text-sm'>Everything {page.workspace.name} has prepared or sent for signature.</p>
        </div>
        {page.newUrl ? (
          <Button asChild>
            <a href={page.newUrl}>New agreement</a>
          </Button>
        ) : null}
      </div>

      <div className='flex flex-wrap items-center justify-between gap-3'>
        <div role='group' aria-label='Show' className='flex flex-wrap gap-2'>
          {AGREEMENT_FILTERS.map((candidate) => (
            <button
              key={candidate.key}
              type='button'
              aria-pressed={filter === candidate.key}
              onClick={() => setFilter(candidate.key)}
              className={`min-h-9 rounded-full border px-3 text-sm ${
                filter === candidate.key
                  ? 'border-gray-900 bg-gray-900 text-white dark:border-gray-100 dark:bg-gray-100 dark:text-gray-900'
                  : 'border-gray-300 hover:bg-gray-50 dark:border-gray-600 dark:hover:bg-gray-800'
              }`}
            >
              {candidate.label}
            </button>
          ))}
        </div>
        <form
          role='search'
          className='flex items-center gap-2'
          onSubmit={(event) => {
            event.preventDefault();
            setAppliedQuery(query);
          }}
        >
          <label htmlFor={searchId} className='sr-only'>
            Search by title, name or email
          </label>
          <Input
            id={searchId}
            type='search'
            value={query}
            maxLength={100}
            placeholder='Search title, name or email'
            className='w-64'
            onChange={(event) => {
              setQuery(event.target.value);
              if (event.target.value === '') setAppliedQuery('');
            }}
          />
          <Button type='submit' variant='outline'>
            Search
          </Button>
        </form>
      </div>

      {page.approvals && page.approvals.length > 0 ? <ApprovalsAlert rows={page.approvals} /> : null}

      {page.attention && page.attention.length > 0 ? <UndeliveredAlert rows={page.attention} /> : null}

      {error ? (
        <Alert variant='destructive'>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      ) : null}

      <div aria-live='polite' aria-busy={loading}>
        {loading ? (
          <p className='text-muted-foreground py-8 text-sm'>Loading agreements…</p>
        ) : rows.length === 0 && !error ? (
          <div className='rounded-lg border border-dashed px-6 py-10 text-center'>
            <p className='font-medium'>
              {appliedQuery.trim() !== ''
                ? `No agreements match “${appliedQuery.trim()}”.`
                : filter === 'all'
                  ? 'No agreements yet.'
                  : `Nothing under “${activeFilter?.label ?? ''}”.`}
            </p>
            {filter === 'all' && appliedQuery.trim() === '' ? (
              <p className='text-muted-foreground mt-1 text-sm'>
                {page.newUrl
                  ? 'Start one from a template or by uploading a PDF.'
                  : 'Agreements sent from this workspace will appear here.'}
              </p>
            ) : null}
          </div>
        ) : rows.length > 0 ? (
          <ul className='divide-y rounded-lg border'>
            {rows.map((row) => {
              const href = detailUrl(row.id);
              const date = keyDate(row);

              return (
                <li key={row.id} className='flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3'>
                  <div className='min-w-0 flex-1'>
                    {href ? (
                      <a href={href} className='font-medium underline-offset-4 hover:underline'>
                        {row.title}
                      </a>
                    ) : (
                      <span className='font-medium'>{row.title}</span>
                    )}
                    <p className='text-muted-foreground truncate text-sm'>{progressSummary(row)}</p>
                  </div>
                  {awaitingApproval.has(row.id) ? (
                    <span
                      className='rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200'
                      data-testid='approval-badge'
                    >
                      Approval requested
                    </span>
                  ) : null}
                  <StateBadge state={row.state} />
                  {date ? (
                    <p className='text-muted-foreground w-40 text-right text-sm max-sm:w-auto max-sm:text-left'>
                      {date.label} <time dateTime={date.iso}>{formatDate(date.iso)}</time>
                    </p>
                  ) : null}
                </li>
              );
            })}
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

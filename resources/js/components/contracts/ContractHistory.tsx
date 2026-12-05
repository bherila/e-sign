import { useCallback, useEffect, useState } from 'react';

import { formatDate } from '@/agreements/model';
import { Button } from '@/components/ui/button';
import { type ContractHistoryEntry, type ContractHistoryPage, historyLabel } from '@/contracts/model';
import { RequestError, requestJson } from '@/lib/requestJson';

interface ContractHistoryProps {
  /** `GET` one page, oldest first; `?cursor=` for the next. */
  url: string;
  /** Changes whenever the contract does, so the history is read again. */
  version?: string | number;
  pageSize?: number;
}

function withQuery(url: string, query: Record<string, string>): string {
  const separator = url.includes('?') ? '&' : '?';

  return url + separator + new URLSearchParams(query).toString();
}

/**
 * Everything that happened to a contract, oldest first, a page at a time: documents signed here,
 * imported, recorded or moved, terms, status, flags and legal holds. Read from the server's audit
 * trail; nothing here is worked out in the browser.
 */
export default function ContractHistory({ url, version, pageSize = 25 }: ContractHistoryProps) {
  const [entries, setEntries] = useState<ContractHistoryEntry[]>([]);
  const [cursor, setCursor] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(
    async (from: string | null, replace: boolean): Promise<void> => {
      setLoading(true);
      setError(null);

      try {
        const page = await requestJson<ContractHistoryPage>(
          withQuery(url, { limit: String(pageSize), ...(from === null ? {} : { cursor: from }) }),
        );

        setEntries((current) => (replace ? page.data : [...current, ...page.data]));
        setCursor(page.meta.next_cursor);
      } catch (failure) {
        setError(failure instanceof RequestError ? failure.message : 'The history could not be loaded.');
      } finally {
        setLoading(false);
      }
    },
    [url, pageSize],
  );

  useEffect(() => {
    void load(null, true);
  }, [load, version]);

  return (
    <div className='grid gap-3'>
      {entries.length > 0 ? (
        <ol className='divide-y rounded-lg border' aria-label='Contract history'>
          {entries.map((entry, index) => (
            <li key={`${entry.at ?? ''}-${index}`} className='grid gap-1 px-4 py-3 text-sm'>
              <p className='flex flex-wrap items-baseline gap-x-2'>
                <span className='font-medium'>{historyLabel(entry.type)}</span>
                {entry.at ? (
                  <time className='text-muted-foreground' dateTime={entry.at}>
                    {formatDate(entry.at, true)}
                  </time>
                ) : null}
                <span className='text-muted-foreground'>· {entry.actor.label ?? entry.actor.type}</span>
              </p>
              <p>{entry.summary}</p>
            </li>
          ))}
        </ol>
      ) : !loading && error === null ? (
        <p className='text-muted-foreground text-sm'>Nothing recorded yet.</p>
      ) : null}

      {error ? (
        <p className='text-destructive text-sm' role='alert'>
          {error}
        </p>
      ) : null}
      {loading ? (
        <p className='text-muted-foreground text-sm' aria-live='polite'>
          Loading the history…
        </p>
      ) : null}

      {cursor !== null && !loading ? (
        <div>
          <Button type='button' variant='outline' size='sm' onClick={() => void load(cursor, false)}>
            Show more
          </Button>
        </div>
      ) : null}
    </div>
  );
}

import { formatDate } from '@/agreements/model';
import ContractStatusBadge from '@/components/contracts/ContractStatusBadge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import {
  type ContractDetail as ContractDetailShape,
  type ContractInstrument,
  counterpartyLabel,
  flagLabel,
  kindLabel,
} from '@/contracts/model';

export interface ContractPayload {
  workspace: { publicId: string; name: string };
  contract: ContractDetailShape;
  /** Per instrument id: the agreement it was signed as, or null when there is none to open. */
  sources: Record<string, { url: string; title: string } | null>;
  listUrl: string;
}

interface ContractDetailProps {
  payload: ContractPayload;
}

function InstrumentSource({ instrument, link }: { instrument: ContractInstrument; link: ContractPayload['sources'][string] }) {
  if (instrument.source === 'imported') {
    return <span>Imported — not executed here</span>;
  }

  if (link) {
    return (
      <span>
        Signed here:{' '}
        <a href={link.url} className='underline underline-offset-4'>
          {link.title}
        </a>
      </span>
    );
  }

  return <span>Signed here (the agreement is no longer available)</span>;
}

/**
 * One contract: who it is with, where it stands, and its history of executed documents in
 * order, each saying where it came from.
 */
export default function ContractDetail({ payload }: ContractDetailProps) {
  const { contract, sources } = payload;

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
                Ended <time dateTime={contract.ended_at}>{formatDate(contract.ended_at)}</time>
              </span>
            ) : null}
          </div>
        </div>
      </div>

      {contract.legal_hold ? (
        <Alert>
          <AlertTitle>Under legal hold</AlertTitle>
          <AlertDescription>No document in this contract will be deleted while the hold is in place.</AlertDescription>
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
        <h2 id='instruments-heading' className='text-lg font-semibold'>
          Documents
        </h2>
        <ol className='divide-y rounded-lg border'>
          {contract.instruments.map((instrument) => (
            <li key={instrument.id} className='grid gap-1 px-4 py-3 text-sm'>
              <p className='font-medium'>
                {kindLabel(instrument.kind)}
                {instrument.restates ? ' (restates all earlier terms)' : ''}
              </p>
              <p className='text-muted-foreground'>
                <InstrumentSource instrument={instrument} link={sources[instrument.id] ?? null} />
              </p>
              <p className='text-muted-foreground'>
                {instrument.executed_at ? (
                  <>
                    Executed <time dateTime={instrument.executed_at}>{formatDate(instrument.executed_at, true)}</time>
                  </>
                ) : (
                  'Execution date not recorded'
                )}
                {instrument.effective_at ? (
                  <>
                    {' · Effective '}
                    <time dateTime={instrument.effective_at}>{formatDate(instrument.effective_at)}</time>
                  </>
                ) : null}
              </p>
            </li>
          ))}
        </ol>
      </section>
    </div>
  );
}

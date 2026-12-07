import { useEffect, useId, useState } from 'react';

import {
  deliveryLabel,
  displayName,
  type EnvelopeState,
  formatDate,
  type Page,
  type Recipient,
  type RecipientDeliveryInfo,
  type RecipientState,
} from '@/agreements/model';
import { describeEvent, type EnvelopeEvent } from '@/agreements/timeline';
import SendRequestPanel, { type SendRequestInfo } from '@/components/agreements/SendRequestPanel';
import StateBadge from '@/components/agreements/StateBadge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { RequestError, requestJson } from '@/lib/requestJson';

export interface AgreementDocument {
  position: number;
  title: string;
  pageCount: number;
  viewUrl: string | null;
}

export interface AgreementArtifact {
  id: string;
  kind: string;
  documentPosition: number | null;
  filename: string;
  bytes: number;
  sha256: string;
  download: string;
}

export interface AgreementPayload {
  workspace: { publicId: string; name: string };
  envelope: {
    id: string;
    title: string;
    state: EnvelopeState;
    signing_mode: 'sequential' | 'parallel';
    created_at: string | null;
    sent_at: string | null;
    completed_at: string | null;
    cancelled_at: string | null;
    declined_at: string | null;
    expired_at: string | null;
    expires_at: string | null;
    cancel_reason: string | null;
    finalization_failure_reason: string | null;
    document_sha256: string;
    recipients: Recipient[];
  };
  settings: {
    signingMode: 'sequential' | 'parallel';
    expiresAt: string | null;
    expiresInHours: number | null;
    requireOtp: boolean;
    allowDecline: boolean;
    showSaveForLater: boolean;
    fromTemplate: boolean;
  };
  documents: AgreementDocument[];
  /** Keyed by recipient id; a recipient never sent a signing message is absent. */
  deliveries?: Record<string, RecipientDeliveryInfo>;
  /** Where to correct a recipient's name or address after send, keyed by recipient id. */
  contactCorrections?: Record<string, string>;
  artifacts: AgreementArtifact[];
  /** The latest request an agent made to send this draft, for those who may decide it. */
  sendRequest?: SendRequestInfo | null;
  permissions: { manage: boolean; readAudit: boolean };
  actions: { send: boolean; cancel: boolean; edit: boolean };
  urls: {
    list: string;
    self: string;
    send: string;
    cancel: string;
    events: string | null;
    evidenceBundle: string | null;
    edit: string | null;
  };
}

interface AgreementDetailProps {
  initial: AgreementPayload;
}

interface SendProblem {
  code: string;
  message: string;
}

const RECIPIENT_STATE_LABELS: Record<RecipientState, string> = {
  pending: 'Waiting for an earlier step',
  active: 'Invited',
  signed: 'Done',
  declined: 'Declined',
  copied: 'Gets a copy when complete',
};

const DESIGNATION_LABELS: Record<string, string> = {
  signer: 'Signer',
  approver: 'Approver',
  cc: 'Copy',
};

const ARTIFACT_LABELS: Record<string, string> = {
  executed_pdf: 'Signed PDF',
  executed_document: 'Signed document',
  completion_report: 'Completion report',
  evidence_json: 'Evidence record (JSON)',
};

function recipientStateLabel(recipient: Recipient): string {
  if (recipient.state === 'signed') {
    return recipient.designation === 'approver' ? 'Approved' : 'Signed';
  }

  return RECIPIENT_STATE_LABELS[recipient.state] ?? recipient.state;
}

/** An exact duration: a draft closing 36 hours after sending says so, not "2 days". */
export function formatDuration(hours: number): string {
  const days = Math.floor(hours / 24);
  const rest = hours % 24;
  const dayPart = days === 0 ? '' : `${days} ${days === 1 ? 'day' : 'days'}`;
  const hourPart = rest === 0 ? '' : `${rest} ${rest === 1 ? 'hour' : 'hours'}`;

  return [dayPart, hourPart].filter((part) => part !== '').join(' ') || '0 hours';
}

function formatBytes(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(0)} KB`;

  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

/** Recipients grouped into their signing stages, cc recipients apart. */
function stagesOf(recipients: Recipient[]): { stages: [number, Recipient[]][]; copies: Recipient[] } {
  const stages = new Map<number, Recipient[]>();
  const copies: Recipient[] = [];

  for (const recipient of recipients) {
    if (recipient.designation === 'cc') {
      copies.push(recipient);
      continue;
    }

    stages.set(recipient.order_index, [...(stages.get(recipient.order_index) ?? []), recipient]);
  }

  return { stages: [...stages.entries()].sort(([a], [b]) => a - b), copies };
}

interface RecipientRowProps {
  recipient: Recipient;
  delivery?: RecipientDeliveryInfo | undefined;
  busy?: boolean;
  onResend?: (url: string) => void;
  correctUrl?: string | undefined;
  onCorrect?: (recipient: Recipient, url: string) => void;
}

function RecipientRow({ recipient, delivery, busy = false, onResend, correctUrl, onCorrect }: RecipientRowProps) {
  const delivered = delivery ? deliveryLabel(delivery) : null;

  const when =
    recipient.signed_at ?? recipient.declined_at ?? recipient.last_reminded_at ?? recipient.invited_at ?? null;
  const whenLabel = recipient.signed_at
    ? recipient.designation === 'approver'
      ? 'Approved'
      : 'Signed'
    : recipient.declined_at
      ? 'Declined'
      : recipient.last_reminded_at
        ? 'Reminded'
        : recipient.invited_at
          ? 'Invited'
          : null;

  return (
    <li className='flex flex-wrap items-start justify-between gap-x-4 gap-y-1 px-4 py-3'>
      <div className='min-w-0'>
        <p className='font-medium'>{displayName(recipient)}</p>
        <p className='text-muted-foreground text-sm break-all'>{recipient.email}</p>
        {recipient.decline_reason ? (
          <p className='mt-1 text-sm'>
            <span className='font-medium'>Reason given:</span> {recipient.decline_reason}
          </p>
        ) : null}
        {delivered && delivery ? (
          <p
            className={`mt-1 text-sm ${delivery.needs_attention ? 'font-medium text-red-700 dark:text-red-400' : 'text-muted-foreground'}`}
            data-testid='recipient-delivery'
          >
            {delivered}
            {delivery.at ? (
              <>
                {' · '}
                <time dateTime={delivery.at}>{formatDate(delivery.at, true)}</time>
              </>
            ) : null}
          </p>
        ) : null}
        {delivery?.needs_attention && delivery.bounce?.message ? (
          <p className='text-muted-foreground mt-1 text-xs break-words'>
            <span className='font-medium'>The receiving server said:</span> {delivery.bounce.message}
          </p>
        ) : null}
        {delivery?.resend_url && onResend ? (
          <Button
            type='button'
            size='sm'
            variant={delivery.needs_attention ? 'default' : 'outline'}
            className='mt-2'
            disabled={busy}
            onClick={() => onResend(delivery.resend_url as string)}
          >
            Resend invitation
          </Button>
        ) : null}
        {correctUrl && onCorrect ? (
          <Button
            type='button'
            size='sm'
            variant='outline'
            className={delivery?.resend_url && onResend ? 'mt-2 ml-2' : 'mt-2'}
            disabled={busy}
            onClick={() => onCorrect(recipient, correctUrl)}
          >
            Correct details
          </Button>
        ) : null}
      </div>
      <div className='text-right text-sm'>
        <p>
          <span className='text-muted-foreground'>{DESIGNATION_LABELS[recipient.designation] ?? recipient.designation} · </span>
          {recipientStateLabel(recipient)}
        </p>
        {when && whenLabel ? (
          <p className='text-muted-foreground'>
            {whenLabel} <time dateTime={when}>{formatDate(when, true)}</time>
          </p>
        ) : null}
      </div>
    </li>
  );
}

function Timeline({ url }: { url: string }) {
  const [events, setEvents] = useState<EnvelopeEvent[] | null>(null);
  const [nextCursor, setNextCursor] = useState<string | null>(null);
  const [loadingMore, setLoadingMore] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const pageUrl = (cursor: string | null): string => (cursor ? `${url}${url.includes('?') ? '&' : '?'}cursor=${encodeURIComponent(cursor)}` : url);

  useEffect(() => {
    let cancelled = false;

    requestJson<Page<EnvelopeEvent>>(url)
      .then((page) => {
        if (cancelled) return;
        setEvents(page.data);
        setNextCursor(page.meta.next_cursor);
      })
      .catch((failure: unknown) => {
        if (!cancelled) setError(failure instanceof RequestError ? failure.message : 'The timeline could not be loaded.');
      });

    return () => {
      cancelled = true;
    };
  }, [url]);

  // The feed is oldest first and paged, so later events (signatures, completion) can be on a
  // later page; they are fetched on request rather than silently left out.
  async function loadMore(): Promise<void> {
    if (!nextCursor) return;

    setLoadingMore(true);

    try {
      const page = await requestJson<Page<EnvelopeEvent>>(pageUrl(nextCursor));
      setEvents((current) => [...(current ?? []), ...page.data]);
      setNextCursor(page.meta.next_cursor);
    } catch (failure) {
      setError(failure instanceof RequestError ? failure.message : 'More of the timeline could not be loaded.');
    } finally {
      setLoadingMore(false);
    }
  }

  if (error && events === null) {
    return <p className='text-destructive text-sm'>{error}</p>;
  }

  if (events === null) {
    return <p className='text-muted-foreground text-sm'>Loading the timeline…</p>;
  }

  if (events.length === 0) {
    return <p className='text-muted-foreground text-sm'>Nothing has happened yet.</p>;
  }

  return (
    <div className='grid gap-3'>
      <ol className='grid gap-3 border-l pl-4'>
        {events.map((event) => (
          <li key={event.id} className='text-sm'>
            <p>{describeEvent(event)}</p>
            <p className='text-muted-foreground'>
              <time dateTime={event.occurred_at} title={event.occurred_at}>
                {formatDate(event.occurred_at, true)}
              </time>
            </p>
          </li>
        ))}
      </ol>
      {error ? <p className='text-destructive text-sm'>{error}</p> : null}
      {nextCursor ? (
        <div>
          <Button type='button' variant='outline' size='sm' disabled={loadingMore} onClick={() => void loadMore()}>
            {loadingMore ? 'Loading…' : 'Show later events'}
          </Button>
        </div>
      ) : null}
    </div>
  );
}

/**
 * One agreement: where it is, who it is with, its documents and — for roles that may read the
 * audit trail — its timeline. Send and cancel are the same transitions the native API makes;
 * a refusal shows the service's own sentence, and a send that is not ready lists every problem
 * at once.
 */
export default function AgreementDetail({ initial }: AgreementDetailProps) {
  const [state, setState] = useState<AgreementPayload>(initial);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [problems, setProblems] = useState<SendProblem[]>([]);
  const [cancelOpen, setCancelOpen] = useState(false);
  const [reason, setReason] = useState('');
  const [notice, setNotice] = useState<string | null>(null);
  const reasonId = useId();
  const correctionNameId = useId();
  const correctionEmailId = useId();
  const [correcting, setCorrecting] = useState<{ recipient: Recipient; url: string } | null>(null);
  const [correctionName, setCorrectionName] = useState('');
  const [correctionEmail, setCorrectionEmail] = useState('');

  const { envelope, settings, urls, actions } = state;
  const { stages, copies } = stagesOf(envelope.recipients);
  const deliveries = state.deliveries ?? {};
  const undelivered = envelope.recipients.filter((recipient) => deliveries[recipient.id]?.needs_attention);
  const resend = (url: string): void => {
    void act(url, {}, 'A new invitation is on its way. The previous link no longer works.');
  };
  const contactCorrections = state.contactCorrections ?? {};
  const startCorrecting = (recipient: Recipient, url: string): void => {
    setError(null);
    setCorrecting({ recipient, url });
    setCorrectionName(recipient.name ?? '');
    setCorrectionEmail(recipient.email ?? '');
  };
  const addressChanging =
    correcting !== null &&
    correctionEmail.trim().toLowerCase() !== (correcting.recipient.email ?? '').trim().toLowerCase();

  async function act(url: string, body: unknown, done: string, method = 'POST'): Promise<boolean> {
    setBusy(true);
    setError(null);
    setProblems([]);
    setNotice(null);

    try {
      setState(await requestJson<AgreementPayload>(url, method, body));
      setNotice(done);
      return true;
    } catch (failure) {
      if (failure instanceof RequestError) {
        const listed = Array.isArray(failure.details.problems) ? (failure.details.problems as SendProblem[]) : [];
        setProblems(listed);
        setError(listed.length > 0 ? 'This agreement cannot be sent yet:' : failure.message);
      } else {
        setError('The change could not be made.');
      }
      return false;
    } finally {
      setBusy(false);
    }
  }

  /**
   * Approve or decline an agent's send request. A refusal because the draft changed, or because
   * the request was settled meanwhile, reloads the page's state so what is shown is current.
   */
  async function decide(url: string, body: unknown, done: string): Promise<boolean> {
    const ok = await act(url, body, done);

    if (!ok) {
      try {
        setState(await requestJson<AgreementPayload>(urls.self));
      } catch {
        // Keep what is shown; the refusal above already says what happened.
      }
    }

    return ok;
  }

  const closedReason =
    envelope.state === 'cancelled'
      ? envelope.cancel_reason
        ? `Cancelled: ${envelope.cancel_reason}`
        : 'This agreement was cancelled.'
      : envelope.state === 'expired'
        ? 'This agreement expired before everyone had signed. Send it again as a new agreement.'
        : envelope.state === 'finalization_failed'
          ? `Everyone has signed, but the sealed PDF could not be produced${envelope.finalization_failure_reason ? `: ${envelope.finalization_failure_reason}` : '.'} This does not recover on its own: ask an administrator of this installation to retry the finalization.`
          : null;

  return (
    <div className='grid gap-8'>
      <div className='grid gap-3'>
        <p className='text-sm'>
          <a href={urls.list} className='underline underline-offset-4'>
            Agreements
          </a>
        </p>
        <div className='flex flex-wrap items-start justify-between gap-4'>
          <div className='min-w-0'>
            <h1 className='text-2xl font-semibold tracking-tight break-words'>{envelope.title}</h1>
            <div className='text-muted-foreground mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm'>
              <StateBadge state={envelope.state} />
              {envelope.sent_at ? (
                <span>
                  Sent <time dateTime={envelope.sent_at}>{formatDate(envelope.sent_at, true)}</time>
                </span>
              ) : envelope.created_at ? (
                <span>
                  Created <time dateTime={envelope.created_at}>{formatDate(envelope.created_at, true)}</time>
                </span>
              ) : null}
              {envelope.completed_at ? (
                <span>
                  Completed <time dateTime={envelope.completed_at}>{formatDate(envelope.completed_at, true)}</time>
                </span>
              ) : null}
            </div>
          </div>
          <div className='flex flex-wrap gap-2'>
            {actions.edit && urls.edit ? (
              <Button asChild variant='outline'>
                <a href={urls.edit}>Edit draft</a>
              </Button>
            ) : null}
            {actions.send ? (
              <Button type='button' disabled={busy} onClick={() => void act(urls.send, {}, 'Sent. Invitations are on their way.')}>
                {busy ? 'Working…' : 'Send for signature'}
              </Button>
            ) : null}
            {actions.cancel ? (
              <Button type='button' variant='outline' disabled={busy} onClick={() => setCancelOpen(true)}>
                {envelope.state === 'draft' ? 'Discard draft' : 'Cancel agreement'}
              </Button>
            ) : null}
          </div>
        </div>
      </div>

      {notice ? (
        <p role='status' className='rounded-md border px-4 py-3 text-sm'>
          {notice}
        </p>
      ) : null}

      {error ? (
        <Alert variant='destructive'>
          <AlertTitle>{error}</AlertTitle>
          {problems.length > 0 ? (
            <AlertDescription>
              <ul className='list-disc pl-5'>
                {problems.map((problem, index) => (
                  <li key={`${problem.code}-${index}`}>{problem.message}</li>
                ))}
              </ul>
            </AlertDescription>
          ) : null}
        </Alert>
      ) : null}

      {state.sendRequest ? (
        <SendRequestPanel
          request={state.sendRequest}
          busy={busy}
          onApprove={(url, digest) => void decide(url, { digest }, 'Approved. The agreement was sent as you; invitations are on their way.')}
          onDecline={(url, declineReason) => decide(url, { reason: declineReason }, 'Declined. The agent can read your reason.')}
        />
      ) : null}

      {undelivered.length > 0 ? (
        <Alert variant='destructive' data-testid='undelivered-alert'>
          <AlertTitle>
            {undelivered.length === 1 && undelivered[0]
              ? `The invitation to ${displayName(undelivered[0])} was not delivered.`
              : `Invitations to ${undelivered.length} recipients were not delivered.`}
          </AlertTitle>
          <AlertDescription>
            They cannot sign until a message reaches them. Check the address with them, then correct it or resend the
            invitation{actions.cancel ? ', or cancel this agreement and send a new one' : ''}.
          </AlertDescription>
        </Alert>
      ) : null}

      {closedReason ? (
        <Alert>
          <AlertDescription>{closedReason}</AlertDescription>
        </Alert>
      ) : null}

      <div className='grid gap-8 lg:grid-cols-[minmax(0,1fr)_18rem]'>
        <div className='grid content-start gap-8'>
          <section aria-labelledby='recipients-heading' className='grid gap-3'>
            <h2 id='recipients-heading' className='text-lg font-semibold'>
              Recipients
            </h2>
            {stages.map(([stage, recipients]) => (
              <div key={stage} className='grid gap-1'>
                {stages.length > 1 && settings.signingMode === 'sequential' ? (
                  <p className='text-muted-foreground text-sm'>
                    Step {stage}
                    {recipients.length > 1 ? ' · at the same time' : ''}
                  </p>
                ) : null}
                <ul className='divide-y rounded-lg border'>
                  {recipients.map((recipient) => (
                    <RecipientRow
                      key={recipient.id}
                      recipient={recipient}
                      delivery={deliveries[recipient.id]}
                      busy={busy}
                      onResend={resend}
                      correctUrl={contactCorrections[recipient.id]}
                      onCorrect={startCorrecting}
                    />
                  ))}
                </ul>
              </div>
            ))}
            {copies.length > 0 ? (
              <div className='grid gap-1'>
                <p className='text-muted-foreground text-sm'>Receive a copy when complete</p>
                <ul className='divide-y rounded-lg border'>
                  {copies.map((recipient) => (
                    <RecipientRow key={recipient.id} recipient={recipient} />
                  ))}
                </ul>
              </div>
            ) : null}
          </section>

          {state.artifacts.length > 0 || urls.evidenceBundle ? (
            <section aria-labelledby='signed-heading' className='grid gap-3'>
              <h2 id='signed-heading' className='text-lg font-semibold'>
                Signed documents
              </h2>
              <ul className='divide-y rounded-lg border'>
                {state.artifacts.map((artifact) => (
                  <li key={artifact.id} className='flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm'>
                    <div className='min-w-0'>
                      <p className='font-medium'>
                        {ARTIFACT_LABELS[artifact.kind] ?? artifact.kind}
                        {artifact.documentPosition !== null && state.documents.length > 1
                          ? ` — document ${artifact.documentPosition}`
                          : ''}
                      </p>
                      <p className='text-muted-foreground break-all'>
                        {artifact.filename} · {formatBytes(artifact.bytes)}
                      </p>
                    </div>
                    <a href={artifact.download} className='underline underline-offset-4'>
                      Download
                    </a>
                  </li>
                ))}
                {urls.evidenceBundle ? (
                  <li className='flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm'>
                    <div>
                      <p className='font-medium'>Evidence bundle</p>
                      <p className='text-muted-foreground'>The original upload, the signed PDF and the evidence, as one zip.</p>
                    </div>
                    <a href={urls.evidenceBundle} className='underline underline-offset-4'>
                      Download
                    </a>
                  </li>
                ) : null}
              </ul>
              <p className='text-muted-foreground text-xs'>
                The signed PDF is sealed with this service’s own certificate. People sign; the seal is not a personal
                certificate of any signer.
              </p>
            </section>
          ) : null}

          <section aria-labelledby='documents-heading' className='grid gap-3'>
            <h2 id='documents-heading' className='text-lg font-semibold'>
              {state.documents.length > 1 ? 'Documents' : 'Document'}
            </h2>
            <ul className='divide-y rounded-lg border'>
              {state.documents.map((document) => (
                <li key={document.position} className='flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm'>
                  <div>
                    <p className='font-medium'>{document.title}</p>
                    <p className='text-muted-foreground'>
                      {document.pageCount} {document.pageCount === 1 ? 'page' : 'pages'} · the exact revision recipients review
                    </p>
                  </div>
                  {document.viewUrl ? (
                    <a href={document.viewUrl} target='_blank' rel='noreferrer' className='underline underline-offset-4'>
                      View
                    </a>
                  ) : null}
                </li>
              ))}
            </ul>
          </section>

          {urls.events ? (
            <section aria-labelledby='timeline-heading' className='grid gap-3'>
              <h2 id='timeline-heading' className='text-lg font-semibold'>
                Timeline
              </h2>
              <p className='text-muted-foreground text-xs'>Times are the service’s own clock, shown in your time zone.</p>
              <Timeline url={urls.events} />
            </section>
          ) : null}
        </div>

        <aside aria-labelledby='settings-heading' className='grid content-start gap-3'>
          <h2 id='settings-heading' className='text-lg font-semibold'>
            Settings
          </h2>
          <dl className='grid gap-3 rounded-lg border p-4 text-sm'>
            <div>
              <dt className='text-muted-foreground'>Signing order</dt>
              <dd>{settings.signingMode === 'parallel' ? 'Everyone at once' : stages.length > 1 ? 'In steps, as listed' : 'One step'}</dd>
            </div>
            <div>
              <dt className='text-muted-foreground'>Closes</dt>
              <dd>
                {settings.expiresAt
                  ? formatDate(settings.expiresAt, true)
                  : settings.expiresInHours === null
                    ? 'Never'
                    : `${formatDuration(settings.expiresInHours)} after sending`}
              </dd>
            </div>
            <div>
              <dt className='text-muted-foreground'>Email code</dt>
              <dd>{settings.requireOtp ? 'Required before signing' : 'Not required'}</dd>
            </div>
            <div>
              <dt className='text-muted-foreground'>Decline</dt>
              <dd>{settings.allowDecline ? 'Recipients may decline' : 'Not offered'}</dd>
            </div>
            <div>
              <dt className='text-muted-foreground'>Finish later</dt>
              <dd>{settings.showSaveForLater ? 'Offered' : 'Not offered'}</dd>
            </div>
          </dl>
        </aside>
      </div>

      <Dialog open={correcting !== null} onOpenChange={(open) => (open ? null : setCorrecting(null))}>
        <DialogContent>
          {correcting ? (
            <form
              className='grid gap-4'
              onSubmit={(event) => {
                event.preventDefault();
                void act(
                  correcting.url,
                  { name: correctionName.trim(), email: correctionEmail.trim() },
                  addressChanging
                    ? 'Details corrected. The link sent to the old address no longer works; if they were waiting to sign, a new invitation is on its way.'
                    : 'Details corrected.',
                  'PATCH',
                ).then((ok) => {
                  if (ok) {
                    setCorrecting(null);
                  }
                });
              }}
            >
              <DialogHeader>
                <DialogTitle>Correct {displayName(correcting.recipient)}&rsquo;s details</DialogTitle>
                <DialogDescription>
                  Fix a misspelled name or a wrong address without starting again. If you change the address, the link
                  already sent stops working, and a new invitation goes to the new address once it is their turn.
                </DialogDescription>
              </DialogHeader>
              {error ? (
                <Alert variant='destructive' data-testid='correction-error'>
                  <AlertTitle>{error}</AlertTitle>
                </Alert>
              ) : null}
              <div className='grid gap-1.5'>
                <Label htmlFor={correctionNameId}>Name</Label>
                <Input
                  id={correctionNameId}
                  value={correctionName}
                  maxLength={255}
                  required
                  onChange={(event) => setCorrectionName(event.target.value)}
                />
              </div>
              <div className='grid gap-1.5'>
                <Label htmlFor={correctionEmailId}>Email</Label>
                <Input
                  id={correctionEmailId}
                  type='email'
                  value={correctionEmail}
                  maxLength={255}
                  required
                  onChange={(event) => setCorrectionEmail(event.target.value)}
                />
              </div>
              <DialogFooter>
                <Button type='button' variant='outline' onClick={() => setCorrecting(null)}>
                  Keep as is
                </Button>
                <Button type='submit' disabled={busy}>
                  Save correction
                </Button>
              </DialogFooter>
            </form>
          ) : null}
        </DialogContent>
      </Dialog>

      <Dialog open={cancelOpen} onOpenChange={(open) => setCancelOpen(open)}>
        <DialogContent>
          <form
            className='grid gap-4'
            onSubmit={(event) => {
              event.preventDefault();
              void act(
                urls.cancel,
                { reason: reason.trim() === '' ? null : reason.trim() },
                envelope.state === 'draft' ? 'Draft discarded.' : 'Cancelled. Recipients who were invited have been told.',
              ).then((ok) => {
                if (ok) {
                  setCancelOpen(false);
                  setReason('');
                }
              });
            }}
          >
            <DialogHeader>
              <DialogTitle>{envelope.state === 'draft' ? 'Discard this draft?' : 'Cancel this agreement?'}</DialogTitle>
              <DialogDescription>
                {envelope.state === 'draft'
                  ? 'Nobody has been sent anything. The draft stays in the list as cancelled.'
                  : 'Nobody can sign it after this. Anyone already invited is told it was withdrawn. Signatures already given are kept in the record but the agreement will not complete.'}
              </DialogDescription>
            </DialogHeader>
            <div className='grid gap-1.5'>
              <Label htmlFor={reasonId}>Reason (optional)</Label>
              <Textarea id={reasonId} value={reason} maxLength={500} rows={3} onChange={(event) => setReason(event.target.value)} />
              <p className='text-muted-foreground text-xs'>Recorded with the cancellation.</p>
            </div>
            <DialogFooter>
              <Button type='button' variant='outline' onClick={() => setCancelOpen(false)}>
                Keep it
              </Button>
              <Button type='submit' variant='destructive' disabled={busy}>
                {envelope.state === 'draft' ? 'Discard draft' : 'Cancel agreement'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}

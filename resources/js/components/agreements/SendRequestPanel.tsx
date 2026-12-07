import { useId, useState } from 'react';

import { formatDate } from '@/agreements/model';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

export type SendRequestState = 'pending' | 'approved' | 'declined' | 'expired' | 'invalidated';

export interface SendRequestDigestField {
  id: string;
  label: string;
  type: string;
  page: number;
  required: boolean;
  read_only: boolean;
  value: string | null;
}

export interface SendRequestDigest {
  /** What Approve sends back: the digest of the draft exactly as this page shows it. */
  sha256: string;
  title: string;
  documents: { position: number; title: string; pageCount: number; viewUrl: string | null }[];
  recipients: {
    id: string;
    schema_recipient_id: string;
    name: string | null;
    email: string | null;
    designation: string;
    order_index: number;
    fields: SendRequestDigestField[];
  }[];
  invitations: { designation: string; subject: string; message: string }[];
  settings: { signing_mode: 'sequential' | 'parallel'; expires_in_hours: number | null; require_otp: boolean };
}

export interface SendRequestInfo {
  id: string;
  state: SendRequestState;
  requestedBy: string;
  requestedVia: 'mcp' | 'rest';
  requestedAt: string;
  expiresAt: string;
  settledAt: string | null;
  settledBy: string | null;
  declineReason: string | null;
  invalidatedReason: 'draft_changed' | 'envelope_sent' | 'envelope_closed' | null;
  canApprove: boolean;
  canDecline: boolean;
  /** Present while the request is pending: exactly what approving it sends. */
  digest: SendRequestDigest | null;
  urls: { approve: string; decline: string };
}

interface SendRequestPanelProps {
  request: SendRequestInfo;
  busy: boolean;
  onApprove: (url: string, digest: string) => void;
  onDecline: (url: string, reason: string | null) => Promise<boolean>;
}

const DESIGNATIONS: Record<string, string> = { signer: 'Signer', approver: 'Approver', cc: 'Gets a copy' };

const INVALIDATED: Record<string, string> = {
  draft_changed: 'The draft was changed after the agent asked, so the request no longer stands.',
  envelope_sent: 'The agreement was sent by a person, so the request no longer stands.',
  envelope_closed: 'The draft was discarded, so the request no longer stands.',
};

/** What became of a request that is no longer waiting, in one sentence. */
export function settledSentence(request: SendRequestInfo): string {
  const by = request.settledBy ? ` by ${request.settledBy}` : '';

  switch (request.state) {
    case 'approved':
      return `Approved${by}. The agreement was sent.`;
    case 'declined':
      return `Declined${by}.${request.declineReason ? ` Reason given: ${request.declineReason}` : ''}`;
    case 'expired':
      return 'Nobody decided before the request expired. Nothing was sent; the agent can ask again.';
    case 'invalidated':
      return `${INVALIDATED[request.invalidatedReason ?? 'draft_changed'] ?? INVALIDATED.draft_changed} Nothing was sent by it.`;
    default:
      return '';
  }
}

/**
 * An agent's request to send this draft (issue #252). While it waits, the person sees exactly
 * what approving it sends — the documents, the recipients in order with their roles and the
 * fields each fills, and the invitation — and approves (the agreement is sent as them) or
 * declines with an optional reason the agent can read. Approve carries the digest this page was
 * rendered from, so a draft that changed since is refused rather than sent.
 */
export default function SendRequestPanel({ request, busy, onApprove, onDecline }: SendRequestPanelProps) {
  const [declining, setDeclining] = useState(false);
  const [reason, setReason] = useState('');
  const reasonId = useId();
  const digest = request.digest;
  const pending = request.state === 'pending';

  if (!pending) {
    return (
      <Alert data-testid='send-request'>
        <AlertTitle>{request.requestedBy} asked to send this agreement</AlertTitle>
        <AlertDescription>
          <p>
            Asked <time dateTime={request.requestedAt}>{formatDate(request.requestedAt, true)}</time>.{' '}
            {settledSentence(request)}
          </p>
        </AlertDescription>
      </Alert>
    );
  }

  return (
    <section
      aria-labelledby='send-request-heading'
      className='grid gap-4 rounded-lg border border-amber-300 bg-amber-50 p-4 dark:border-amber-700 dark:bg-amber-950/40'
      data-testid='send-request'
    >
      <div className='grid gap-1'>
        <h2 id='send-request-heading' className='text-lg font-semibold'>
          Approval requested
        </h2>
        <p className='text-sm'>
          {request.requestedBy} asked to send this agreement on{' '}
          <time dateTime={request.requestedAt}>{formatDate(request.requestedAt, true)}</time>. Nothing has been sent.{' '}
          {request.canApprove
            ? 'Approving sends it as you, exactly as shown here.'
            : 'Someone who may send agreements in this workspace can approve it; you can decline it.'}{' '}
          The request expires <time dateTime={request.expiresAt}>{formatDate(request.expiresAt, true)}</time>.
        </p>
      </div>

      {digest ? (
        <div className='grid gap-4 text-sm'>
          <div className='grid gap-1'>
            <h3 className='font-medium'>{digest.documents.length > 1 ? 'Documents' : 'Document'}</h3>
            <ul className='grid gap-1'>
              {digest.documents.map((document) => (
                <li key={document.position}>
                  {document.title} · {document.pageCount} {document.pageCount === 1 ? 'page' : 'pages'}
                  {document.viewUrl ? (
                    <>
                      {' · '}
                      <a href={document.viewUrl} target='_blank' rel='noreferrer' className='underline underline-offset-4'>
                        Preview
                      </a>
                    </>
                  ) : null}
                </li>
              ))}
            </ul>
          </div>

          <div className='grid gap-1'>
            <h3 className='font-medium'>Recipients, in signing order</h3>
            <ol className='grid gap-2' data-testid='send-request-recipients'>
              {digest.recipients.map((recipient) => (
                <li key={recipient.id} className='rounded-md border bg-white/60 p-3 dark:bg-black/20'>
                  <p>
                    <span className='font-medium'>{recipient.name ?? recipient.email ?? recipient.schema_recipient_id}</span>
                    {recipient.email ? <span className='text-muted-foreground'> · {recipient.email}</span> : null}
                  </p>
                  <p className='text-muted-foreground'>
                    {DESIGNATIONS[recipient.designation] ?? recipient.designation}
                    {recipient.designation === 'cc' || digest.settings.signing_mode === 'parallel'
                      ? ''
                      : ` · step ${recipient.order_index}`}
                  </p>
                  {recipient.fields.length > 0 ? (
                    <ul className='mt-2 grid gap-0.5'>
                      {recipient.fields.map((field) => (
                        <li key={field.id}>
                          {field.label}
                          <span className='text-muted-foreground'>
                            {' '}
                            ({field.type}, page {field.page}
                            {field.required ? ', required' : ''})
                          </span>
                          {field.value !== null ? (
                            <>
                              : <span className='font-medium'>{field.value}</span>
                            </>
                          ) : null}
                        </li>
                      ))}
                    </ul>
                  ) : null}
                </li>
              ))}
            </ol>
          </div>

          {digest.invitations.length > 0 ? (
            <div className='grid gap-1'>
              <h3 className='font-medium'>The invitation</h3>
              {digest.invitations.map((invitation) => (
                <div key={invitation.designation}>
                  <p>
                    <span className='text-muted-foreground'>Subject: </span>
                    {invitation.subject}
                  </p>
                  <p className='text-muted-foreground'>{invitation.message}</p>
                </div>
              ))}
            </div>
          ) : null}
        </div>
      ) : null}

      {declining ? (
        <form
          className='grid gap-2'
          onSubmit={(event) => {
            event.preventDefault();
            void onDecline(request.urls.decline, reason.trim() === '' ? null : reason.trim()).then((ok) => {
              if (ok) {
                setDeclining(false);
                setReason('');
              }
            });
          }}
        >
          <Label htmlFor={reasonId}>Reason for the agent (optional)</Label>
          <Textarea id={reasonId} value={reason} maxLength={500} rows={3} onChange={(event) => setReason(event.target.value)} />
          <div className='flex flex-wrap gap-2'>
            <Button type='submit' variant='destructive' disabled={busy}>
              Decline request
            </Button>
            <Button type='button' variant='outline' disabled={busy} onClick={() => setDeclining(false)}>
              Back
            </Button>
          </div>
        </form>
      ) : (
        <div className='flex flex-wrap gap-2'>
          {request.canApprove && digest ? (
            <Button type='button' disabled={busy} onClick={() => onApprove(request.urls.approve, digest.sha256)}>
              {busy ? 'Working…' : 'Approve and send'}
            </Button>
          ) : null}
          {request.canDecline ? (
            <Button type='button' variant='outline' disabled={busy} onClick={() => setDeclining(true)}>
              Decline
            </Button>
          ) : null}
        </div>
      )}
    </section>
  );
}

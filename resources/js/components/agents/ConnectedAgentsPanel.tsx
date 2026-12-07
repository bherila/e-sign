import { useId, useState } from 'react';

import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { RequestError, requestJson } from '@/lib/requestJson';

import type { AgentPermissions } from './agentPermissions';

/**
 * What a connection may do now on one protected resource: the scopes every live token it holds
 * there carries, cut down to its person's role. `scopesRecorded` is false when a token's scopes
 * are no longer stored, and the scopes shown are then the most that resource allows.
 */
export interface AgentGrantRow {
  resource: string | null;
  scopes: string[];
  scopesRecorded: boolean;
}

export interface AgentConnectionRow {
  id: string;
  client: { id: string; name: string };
  person: { name: string; isYou: boolean };
  role: string | null;
  grants: AgentGrantRow[];
  createdAt: string;
  lastUsedAt: string | null;
  disconnectUrl: string | null;
}

export interface AgentCredentialRow {
  prefix: string;
  label: string;
  scopes: string[];
  createdAt: string;
  lastUsedAt: string | null;
  expiresAt: string | null;
  maySend: boolean;
  sendUrl: string;
  revokeUrl: string;
}

export interface ConnectedAgentsState {
  workspace: { publicId: string; name: string };
  viewer: { managesAgents: boolean };
  mcp: { instanceEnabled: boolean; workspaceEnabled: boolean; endpoint: string };
  me: { permissions: AgentPermissions; url: string };
  connections: AgentConnectionRow[];
  credentials: AgentCredentialRow[] | null;
  urls: { self: string; settings: string | null; members: string | null };
}

interface ConnectedAgentsPanelProps {
  initial: ConnectedAgentsState;
}

function formatWhen(iso: string | null, never = 'Never'): string {
  if (iso === null) {
    return never;
  }

  const date = new Date(iso);

  return Number.isNaN(date.getTime()) ? iso : date.toLocaleString();
}

function resourceLabel(resource: string | null): string {
  switch (resource) {
    case 'mcp':
      return 'MCP endpoint';
    case 'rest':
      return 'REST API';
    default:
      return 'Unknown';
  }
}

/**
 * Said before every disconnect and revoke: removing a credential ends its API access at once, but
 * a download link it was already given is a capability of its own, valid until it expires.
 */
export const DOWNLOAD_LINK_NOTE =
  'Download links it was already given are not ended: each keeps working until it expires, up to 15 minutes after it was issued.';

function Scopes({ scopes }: { scopes: string[] }) {
  if (scopes.length === 0) {
    return <span className='text-muted-foreground text-sm'>None</span>;
  }

  return (
    <span className='flex flex-wrap gap-1'>
      {scopes.map((scope) => (
        <Badge key={scope} variant='secondary'>
          {scope}
        </Badge>
      ))}
    </span>
  );
}

interface MyPermissionProps {
  label: string;
  hint: string;
  ceiling: boolean;
  choice: boolean;
  disabled: boolean;
  onChange: (next: boolean) => void;
}

/**
 * One of the viewer's own agent permissions: their choice, which they may turn down, or back up
 * as far as the ceiling an owner or administrator set. Above a ceiling that is off there is
 * nothing to choose, so the box is off and says why.
 */
/** Each protected resource a connection's live tokens reach, with what it may do there. */
function Grants({ grants }: { grants: AgentGrantRow[] }) {
  return (
    <ul className='flex flex-col gap-2'>
      {grants.map((grant) => (
        <li key={grant.resource ?? ''} className='flex flex-col gap-1'>
          <span className='text-sm'>{resourceLabel(grant.resource)}</span>
          <Scopes scopes={grant.scopes} />
          {grant.scopesRecorded ? null : (
            <span className='text-muted-foreground text-xs'>Not recorded: shown as the most this API allows their role.</span>
          )}
        </li>
      ))}
    </ul>
  );
}

function MyPermission({ label, hint, ceiling, choice, disabled, onChange }: MyPermissionProps) {
  const hintId = useId();

  return (
    <div className='flex flex-col gap-1'>
      <Label className='text-sm font-medium'>
        <Checkbox
          checked={ceiling && choice}
          disabled={disabled || !ceiling}
          aria-describedby={hintId}
          onCheckedChange={(checked) => onChange(checked === true)}
        />
        {label}
      </Label>
      <p id={hintId} className='text-muted-foreground text-xs'>
        {ceiling ? hint : 'An owner or administrator of this workspace has not allowed this for you.'}
      </p>
    </div>
  );
}

/**
 * A workspace's connected agents: the OAuth connections people made, the viewer's own agent
 * permissions, and, for owners and administrators, the service credentials that may reach the
 * MCP endpoint, with whether each may send.
 *
 * The page offers only what the viewer may do (their own connections; everyone's and the
 * credentials when they manage the workspace's agents) but decides nothing: the server refuses
 * anything it would not allow, and its sentence is shown as it was written. Every successful
 * answer is the page's whole current state.
 */
export default function ConnectedAgentsPanel({ initial }: ConnectedAgentsPanelProps) {
  const [state, setState] = useState<ConnectedAgentsState>(initial);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  async function run(url: string, done: string, method = 'DELETE', body?: unknown): Promise<void> {
    setBusy(true);
    setError(null);
    setNotice(null);

    try {
      setState(await requestJson<ConnectedAgentsState>(url, method, body));
      setNotice(done);
    } catch (failure) {
      setError(failure instanceof RequestError ? failure.message : 'The change could not be made.');
    } finally {
      setBusy(false);
    }
  }

  function disconnect(connection: AgentConnectionRow): void {
    if (connection.disconnectUrl === null) {
      return;
    }

    const whose = connection.person.isYou ? 'your' : `${connection.person.name}'s`;

    if (
      !window.confirm(
        `Disconnect ${whose} ${connection.client.name} from ${state.workspace.name}? Its access to the API and the MCP endpoint ends at once, and it cannot renew it; connecting it again needs consent again. ${DOWNLOAD_LINK_NOTE}`,
      )
    ) {
      return;
    }

    void run(connection.disconnectUrl, `Disconnected ${connection.client.name}.`);
  }

  function revoke(credential: AgentCredentialRow): void {
    if (
      !window.confirm(
        `Revoke the credential "${credential.label}" (${credential.prefix})? It stops working everywhere at once, the REST API included, and cannot be restored; an operator issues a new one. ${DOWNLOAD_LINK_NOTE}`,
      )
    ) {
      return;
    }

    void run(credential.revokeUrl, `Revoked ${credential.prefix}.`);
  }

  function changeMine(permission: 'may_connect' | 'may_send', next: boolean): void {
    if (
      permission === 'may_connect' &&
      !next &&
      !window.confirm(
        `Stop connecting agents to ${state.workspace.name}? Every agent you connected here is disconnected now; connecting one again needs your consent again.`,
      )
    ) {
      return;
    }

    const done =
      permission === 'may_connect'
        ? next
          ? 'Saved. You may connect agents to this workspace.'
          : 'Saved. You may not connect agents to this workspace, and yours here are disconnected.'
        : next
          ? 'Saved. Your agents may send, cancel and resend invitations here.'
          : 'Saved. Your agents may prepare drafts here; you send them.';

    void run(state.me.url, done, 'PUT', { [permission]: next });
  }

  function changeCredentialSend(credential: AgentCredentialRow, next: boolean): void {
    void run(
      credential.sendUrl,
      next ? `${credential.prefix} may now send over MCP.` : `${credential.prefix} may no longer send over MCP.`,
      'PUT',
      { may_send: next },
    );
  }

  const switchedOff = !state.mcp.instanceEnabled || !state.mcp.workspaceEnabled;
  const mine = state.me.permissions;

  return (
    <div className='flex flex-col gap-8'>
      {error !== null ? (
        <Alert variant='destructive' role='alert'>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      ) : null}
      {notice !== null ? (
        <p role='status' className='text-muted-foreground text-sm'>
          {notice}
        </p>
      ) : null}

      <section aria-labelledby='mcp-status-heading' className='flex flex-col gap-1 text-sm'>
        <h2 id='mcp-status-heading' className='text-lg font-semibold'>
          MCP endpoint
        </h2>
        <p>
          <code>{state.mcp.endpoint}</code>
        </p>
        {switchedOff ? (
          <p>
            {state.mcp.instanceEnabled
              ? 'MCP access is off for this workspace: the endpoint answers its agents as if it did not exist.'
              : 'The MCP endpoint is switched off for this whole installation.'}
          </p>
        ) : (
          <p>
            Agents may prepare drafts. Whether one may also send, cancel and resend invitations depends on whose it is: a
            person&rsquo;s agent per their agent permissions, a service credential per its own setting below.
          </p>
        )}
        {state.urls.settings !== null ? (
          <p>
            <a href={state.urls.settings} className='underline underline-offset-4'>
              MCP access is in Settings
            </a>
            {state.urls.members !== null ? (
              <>
                {'; each member\u2019s agent permissions are on the '}
                <a href={state.urls.members} className='underline underline-offset-4'>
                  members page
                </a>
              </>
            ) : null}
            .
          </p>
        ) : null}
      </section>

      <section aria-labelledby='my-permissions-heading' className='flex flex-col gap-3'>
        <h2 id='my-permissions-heading' className='text-lg font-semibold'>
          My agent permissions
        </h2>
        <p className='text-muted-foreground text-sm'>
          What agents you connect to {state.workspace.name} may do for you. You can turn each down, or back up as far as an
          owner or administrator allows.
        </p>
        <MyPermission
          label='I may connect agents to this workspace'
          hint='When off, the consent screen will not connect an agent to this workspace for you, and every agent you connected here is disconnected.'
          ceiling={mine.connectCeiling}
          choice={mine.connectChoice}
          disabled={busy}
          onChange={(next) => changeMine('may_connect', next)}
        />
        <MyPermission
          label='My agents may send, cancel and resend invitations'
          hint='Each of these emails people. When off, your agents prepare drafts and you send them from Agreements, over MCP and the REST API alike.'
          ceiling={mine.sendCeiling}
          choice={mine.sendChoice}
          disabled={busy}
          onChange={(next) => changeMine('may_send', next)}
        />
      </section>

      <section aria-labelledby='connections-heading'>
        <h2 id='connections-heading' className='text-lg font-semibold mb-1'>
          {state.viewer.managesAgents ? 'OAuth connections' : 'Your connections'}
        </h2>
        <p className='text-muted-foreground text-sm mb-3'>
          Each connection acts as its person, and never does more than their role here allows. Its access is every
          grant it still holds, for each API it reaches: the scopes shown are what it may do now, whichever it last used.
        </p>
        {state.connections.length === 0 ? (
          <p className='text-muted-foreground text-sm'>
            {state.viewer.managesAgents
              ? 'Nobody has connected an agent to this workspace.'
              : 'You have not connected an agent to this workspace.'}
          </p>
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Agent</TableHead>
                <TableHead>Person</TableHead>
                <TableHead>Access now</TableHead>
                <TableHead>Connected</TableHead>
                <TableHead>Last used</TableHead>
                <TableHead>
                  <span className='sr-only'>Actions</span>
                </TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {state.connections.map((connection) => (
                <TableRow key={connection.id}>
                  <TableCell className='font-medium'>{connection.client.name}</TableCell>
                  <TableCell>
                    {connection.person.isYou ? `${connection.person.name} (you)` : connection.person.name}
                    {connection.role !== null ? (
                      <span className='text-muted-foreground block text-xs'>{connection.role}</span>
                    ) : null}
                  </TableCell>
                  <TableCell>
                    <Grants grants={connection.grants} />
                  </TableCell>
                  <TableCell>{formatWhen(connection.createdAt)}</TableCell>
                  <TableCell>{formatWhen(connection.lastUsedAt)}</TableCell>
                  <TableCell className='text-right'>
                    {connection.disconnectUrl !== null ? (
                      <Button
                        variant='outline'
                        size='sm'
                        disabled={busy}
                        onClick={() => disconnect(connection)}
                        aria-label={`Disconnect ${connection.client.name} for ${connection.person.name}`}
                      >
                        Disconnect
                      </Button>
                    ) : null}
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </section>

      {state.credentials !== null ? (
        <section aria-labelledby='credentials-heading'>
          <h2 id='credentials-heading' className='text-lg font-semibold mb-1'>
            Service credentials with MCP access
          </h2>
          <p className='text-muted-foreground text-sm mb-3'>
            Credentials an operator issued with <code>mcp:use</code>, for agents that run on their own. &ldquo;May send&rdquo;
            offers one the MCP tools that send, cancel and resend invitations; its REST access is what its scopes allow.
            Revoking one ends it everywhere, the REST API included.
          </p>
          {state.credentials.length === 0 ? (
            <p className='text-muted-foreground text-sm'>No credential of this workspace may reach the MCP endpoint.</p>
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Label</TableHead>
                  <TableHead>Prefix</TableHead>
                  <TableHead>Scopes</TableHead>
                  <TableHead>Last used</TableHead>
                  <TableHead>Expires</TableHead>
                  <TableHead>May send</TableHead>
                  <TableHead>
                    <span className='sr-only'>Actions</span>
                  </TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {state.credentials.map((credential) => (
                  <TableRow key={credential.prefix}>
                    <TableCell className='font-medium'>{credential.label}</TableCell>
                    <TableCell>
                      <code>{credential.prefix}</code>
                    </TableCell>
                    <TableCell>
                      <Scopes scopes={credential.scopes} />
                    </TableCell>
                    <TableCell>{formatWhen(credential.lastUsedAt)}</TableCell>
                    <TableCell>{formatWhen(credential.expiresAt, 'Does not expire')}</TableCell>
                    <TableCell>
                      <Checkbox
                        checked={credential.maySend}
                        disabled={busy}
                        aria-label={`${credential.label} may send`}
                        onCheckedChange={(checked) => changeCredentialSend(credential, checked === true)}
                      />
                    </TableCell>
                    <TableCell className='text-right'>
                      <Button
                        variant='outline'
                        size='sm'
                        disabled={busy}
                        onClick={() => revoke(credential)}
                        aria-label={`Revoke ${credential.label}`}
                      >
                        Revoke
                      </Button>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}
        </section>
      ) : null}
    </div>
  );
}

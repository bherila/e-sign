import { useState } from 'react';

import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { RequestError, requestJson } from '@/lib/requestJson';

export interface AgentConnectionRow {
  id: string;
  client: { id: string; name: string };
  person: { name: string; isYou: boolean };
  role: string | null;
  resource: string | null;
  scopes: string[];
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
  revokeUrl: string;
}

export interface ConnectedAgentsState {
  workspace: { publicId: string; name: string };
  viewer: { managesAgents: boolean };
  mcp: { instanceEnabled: boolean; workspaceEnabled: boolean; agentsMaySend: boolean; endpoint: string };
  connections: AgentConnectionRow[];
  credentials: AgentCredentialRow[] | null;
  urls: { self: string; settings: string | null };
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

/**
 * A workspace's connected agents: the OAuth connections people made, and, for owners and
 * administrators, the service credentials that may reach the MCP endpoint.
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

  async function run(url: string, done: string): Promise<void> {
    setBusy(true);
    setError(null);
    setNotice(null);

    try {
      setState(await requestJson<ConnectedAgentsState>(url, 'DELETE'));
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
        `Disconnect ${whose} ${connection.client.name} from ${state.workspace.name}? It stops working at its next request; connecting it again needs consent again.`,
      )
    ) {
      return;
    }

    void run(connection.disconnectUrl, `Disconnected ${connection.client.name}.`);
  }

  function revoke(credential: AgentCredentialRow): void {
    if (
      !window.confirm(
        `Revoke the credential "${credential.label}" (${credential.prefix})? It stops working everywhere at once, the REST API included, and cannot be restored; an operator issues a new one.`,
      )
    ) {
      return;
    }

    void run(credential.revokeUrl, `Revoked ${credential.prefix}.`);
  }

  const switchedOff = !state.mcp.instanceEnabled || !state.mcp.workspaceEnabled;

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
            {state.mcp.agentsMaySend
              ? 'Agents may prepare drafts and also send, cancel and resend invitations.'
              : 'Agents may prepare drafts; a person sends them.'}
          </p>
        )}
        {state.urls.settings !== null ? (
          <p>
            <a href={state.urls.settings} className='underline underline-offset-4'>
              Change these in Settings
            </a>
          </p>
        ) : null}
      </section>

      <section aria-labelledby='connections-heading'>
        <h2 id='connections-heading' className='text-lg font-semibold mb-1'>
          {state.viewer.managesAgents ? 'OAuth connections' : 'Your connections'}
        </h2>
        <p className='text-muted-foreground text-sm mb-3'>
          Each connection acts as its person, and never does more than their role here allows: the scopes shown are
          what it may do now.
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
                <TableHead>Reaches</TableHead>
                <TableHead>Scopes</TableHead>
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
                  <TableCell>{resourceLabel(connection.resource)}</TableCell>
                  <TableCell>
                    <Scopes scopes={connection.scopes} />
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
            Credentials an operator issued with <code>mcp:use</code>, for agents that run on their own. Revoking one ends
            it everywhere, the REST API included.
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

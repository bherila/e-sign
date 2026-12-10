import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import type { AgentPermissions } from './agentPermissions';
import ConnectedAgentsPanel, {
  type AgentConnectionRow,
  type ConnectedAgentsState,
  DOWNLOAD_LINK_NOTE,
} from './ConnectedAgentsPanel';

/**
 * The page offers what the viewer may do and shows what the server answered: a disconnect or a
 * revoke is a DELETE to the URL the server gave, confirmed first, and the page becomes the state
 * the server returns. A refusal is shown in the server's words and changes nothing.
 */

function connection(isYou = false): AgentConnectionRow {
  return {
    id: 'conn-1',
    client: { id: 'client-1', name: 'Synthetic chat client' },
    person: { name: 'Example Sender', isYou },
    role: 'Sender',
    grants: [{ resource: 'mcp', scopes: ['mcp:use', 'envelopes:read'], scopesRecorded: true }],
    createdAt: '2026-06-15T12:00:00+00:00',
    lastUsedAt: null,
    disconnectUrl: '/workspaces/ws/agents/connections/conn-1',
  };
}

function permissions(overrides: Partial<AgentPermissions> = {}): AgentPermissions {
  const base = { connectCeiling: true, connectChoice: true, sendCeiling: false, sendChoice: true, ...overrides };

  return { ...base, mayConnect: base.connectCeiling && base.connectChoice, maySend: base.sendCeiling && base.sendChoice };
}

function state(overrides: Partial<ConnectedAgentsState> = {}): ConnectedAgentsState {
  return {
    workspace: { publicId: 'ws', name: 'Synthetic Workspace' },
    viewer: { managesAgents: true },
    mcp: { instanceEnabled: true, workspaceEnabled: true, endpoint: 'https://esign.example.test/api/v1/mcp' },
    me: { permissions: permissions(), url: '/workspaces/ws/agents/permissions' },
    connections: [connection()],
    credentials: [
      {
        prefix: 'esk_abcdefghijkl',
        label: 'Reporting agent',
        scopes: ['envelopes:read', 'mcp:use'],
        createdAt: '2026-06-15T12:00:00+00:00',
        lastUsedAt: null,
        expiresAt: null,
        maySend: false,
        sendUrl: '/workspaces/ws/agents/credentials/esk_abcdefghijkl/send',
        revokeUrl: '/workspaces/ws/agents/credentials/esk_abcdefghijkl',
      },
    ],
    urls: { self: '/workspaces/ws/agents', settings: '/workspaces/ws/settings', members: '/workspaces/ws/members' },
    ...overrides,
  };
}

function fetchMock(): jest.Mock {
  return globalThis.fetch as unknown as jest.Mock;
}

function respond(status: number, body: unknown): void {
  fetchMock().mockResolvedValueOnce({
    ok: status >= 200 && status < 300,
    status,
    text: () => Promise.resolve(JSON.stringify(body)),
  });
}

beforeEach(() => {
  globalThis.fetch = jest.fn() as unknown as typeof fetch;
  window.confirm = jest.fn(() => true);
});

describe('ConnectedAgentsPanel', () => {
  it('lists connections with their scopes and, for a manager, the credentials', () => {
    render(<ConnectedAgentsPanel initial={state()} />);

    expect(screen.getByText('Synthetic chat client')).toBeTruthy();
    expect(screen.getByText('MCP endpoint', { selector: 'li > span' })).toBeTruthy();
    expect(screen.getByText('Reporting agent')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Revoke Reporting agent' })).toBeTruthy();
    expect(screen.getByRole('link', { name: 'MCP access is in Settings' })).toBeTruthy();
    expect(screen.getByRole('link', { name: 'members page' }).getAttribute('href')).toBe('/workspaces/ws/members');
  });

  it('shows every grant a connection still holds, not only the latest', () => {
    render(
      <ConnectedAgentsPanel
        initial={state({
          connections: [
            {
              ...connection(),
              grants: [
                { resource: 'mcp', scopes: ['envelopes:read', 'mcp:use'], scopesRecorded: true },
                { resource: 'rest', scopes: ['envelopes:read', 'envelopes:write'], scopesRecorded: false },
              ],
            },
          ],
        })}
      />,
    );

    expect(screen.getByText('MCP endpoint', { selector: 'li > span' })).toBeTruthy();
    expect(screen.getByText('REST API', { selector: 'li > span' })).toBeTruthy();
    expect(screen.getByText('envelopes:write')).toBeTruthy();
    expect(screen.getAllByText('Not recorded: shown as the most this API allows their role.')).toHaveLength(1);
  });

  it('says before a disconnect that download links already given outlive it', () => {
    const confirm = jest.fn(() => false);
    window.confirm = confirm;

    render(<ConnectedAgentsPanel initial={state()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Disconnect Synthetic chat client for Example Sender' }));

    expect(confirm).toHaveBeenCalledTimes(1);
    const message = String((confirm.mock.calls[0] as unknown[])[0]);
    expect(message).toContain('ends at once');
    expect(message).toContain(DOWNLOAD_LINK_NOTE);
    expect(message).toMatch(/download links/i);
    expect(message).toContain('up to 15 minutes');
    expect(fetchMock()).not.toHaveBeenCalled();
  });

  it('offers a member only their own connections and no credentials', () => {
    render(
      <ConnectedAgentsPanel
        initial={state({
          viewer: { managesAgents: false },
          credentials: null,
          urls: { self: '/workspaces/ws/agents', settings: null, members: null },
          connections: [connection(true)],
        })}
      />,
    );

    expect(screen.getByRole('heading', { name: 'Your connections' })).toBeTruthy();
    expect(screen.queryByText('Service credentials with MCP access')).toBeNull();
    expect(screen.queryByRole('link', { name: 'MCP access is in Settings' })).toBeNull();
    // Their own permissions are theirs to see and set.
    expect(screen.getByRole('heading', { name: 'My agent permissions' })).toBeTruthy();
    expect(screen.getByText('Example Sender (you)')).toBeTruthy();
  });

  it('disconnects through the URL the server gave and shows the state it returns', async () => {
    respond(200, state({ connections: [] }));

    render(<ConnectedAgentsPanel initial={state()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Disconnect Synthetic chat client for Example Sender' }));

    await waitFor(() => expect(screen.getByText('Nobody has connected an agent to this workspace.')).toBeTruthy());
    const [url, init] = fetchMock().mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/workspaces/ws/agents/connections/conn-1');
    expect(init.method).toBe('DELETE');
    expect(screen.getByRole('status').textContent).toContain('Disconnected Synthetic chat client');
  });

  it('does nothing when the confirmation is declined', () => {
    window.confirm = jest.fn(() => false);

    render(<ConnectedAgentsPanel initial={state()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Revoke Reporting agent' }));

    expect(fetchMock()).not.toHaveBeenCalled();
  });

  it('shows a refusal in the server’s words and keeps the list', async () => {
    respond(403, { message: 'This action is unauthorized.' });

    render(<ConnectedAgentsPanel initial={state()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Revoke Reporting agent' }));

    expect(await screen.findByRole('alert')).toHaveProperty('textContent', 'This action is unauthorized.');
    expect(screen.getByText('Reporting agent')).toBeTruthy();
  });

  it('says when MCP access is off for the workspace', () => {
    render(<ConnectedAgentsPanel initial={state({ mcp: { ...state().mcp, workspaceEnabled: false } })} />);

    expect(screen.getByText(/MCP access is off for this workspace/)).toBeTruthy();
  });

  it('shows the viewer’s own permissions, with what is above their ceiling off and not offered', () => {
    render(<ConnectedAgentsPanel initial={state()} />);

    const connect = screen.getByRole('checkbox', { name: 'I may connect agents to this workspace' });
    const send = screen.getByRole('checkbox', { name: 'My agents may send, cancel and resend invitations' });

    expect(connect.getAttribute('aria-checked')).toBe('true');
    expect(send.getAttribute('aria-checked')).toBe('false');
    expect(send.getAttribute('aria-disabled')).toBe('true');
    expect(screen.getByText('An owner or administrator of this workspace has not allowed this for you.')).toBeTruthy();
  });

  it('turns the viewer’s own send down through their permissions URL and shows what the server stored', async () => {
    respond(200, state({ me: { permissions: permissions({ sendCeiling: true, sendChoice: false }), url: '/workspaces/ws/agents/permissions' } }));

    render(<ConnectedAgentsPanel initial={state({ me: { permissions: permissions({ sendCeiling: true }), url: '/workspaces/ws/agents/permissions' } })} />);
    const send = (): HTMLElement => screen.getByRole('checkbox', { name: 'My agents may send, cancel and resend invitations' });
    expect(send().getAttribute('aria-checked')).toBe('true');
    fireEvent.click(send());

    await waitFor(() => expect(send().getAttribute('aria-checked')).toBe('false'));
    const [url, init] = fetchMock().mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/workspaces/ws/agents/permissions');
    expect(init.method).toBe('PUT');
    expect(JSON.parse(init.body as string)).toEqual({ may_send: false });
    expect(screen.getByRole('status').textContent).toContain('you send them');
  });

  it('asks before the viewer stops connecting agents, because that disconnects theirs', () => {
    window.confirm = jest.fn(() => false);

    render(<ConnectedAgentsPanel initial={state()} />);
    fireEvent.click(screen.getByRole('checkbox', { name: 'I may connect agents to this workspace' }));

    expect(window.confirm).toHaveBeenCalled();
    expect(fetchMock()).not.toHaveBeenCalled();
  });

  it('lets a manager decide whether each credential may send', async () => {
    const allowed = state();
    allowed.credentials = (allowed.credentials ?? []).map((credential) => ({ ...credential, maySend: true }));
    respond(200, allowed);

    render(<ConnectedAgentsPanel initial={state()} />);
    const box = (): HTMLElement => screen.getByRole('checkbox', { name: 'Reporting agent may send' });
    expect(box().getAttribute('aria-checked')).toBe('false');
    fireEvent.click(box());

    await waitFor(() => expect(box().getAttribute('aria-checked')).toBe('true'));
    const [url, init] = fetchMock().mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/workspaces/ws/agents/credentials/esk_abcdefghijkl/send');
    expect(init.method).toBe('PUT');
    expect(JSON.parse(init.body as string)).toEqual({ may_send: true });
  });
});

import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import ConnectedAgentsPanel, { type AgentConnectionRow, type ConnectedAgentsState } from './ConnectedAgentsPanel';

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
    resource: 'mcp',
    scopes: ['mcp:use', 'envelopes:read'],
    createdAt: '2026-06-15T12:00:00+00:00',
    lastUsedAt: null,
    disconnectUrl: '/workspaces/ws/agents/connections/conn-1',
  };
}

function state(overrides: Partial<ConnectedAgentsState> = {}): ConnectedAgentsState {
  return {
    workspace: { publicId: 'ws', name: 'Synthetic Workspace' },
    viewer: { managesAgents: true },
    mcp: { instanceEnabled: true, workspaceEnabled: true, agentsMaySend: false, endpoint: 'https://esign.example.test/api/v1/mcp' },
    connections: [connection()],
    credentials: [
      {
        prefix: 'esk_abcdefghijkl',
        label: 'Reporting agent',
        scopes: ['envelopes:read', 'mcp:use'],
        createdAt: '2026-06-15T12:00:00+00:00',
        lastUsedAt: null,
        expiresAt: null,
        revokeUrl: '/workspaces/ws/agents/credentials/esk_abcdefghijkl',
      },
    ],
    urls: { self: '/workspaces/ws/agents', settings: '/workspaces/ws/settings' },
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
    expect(screen.getByText('MCP endpoint', { selector: 'td' })).toBeTruthy();
    expect(screen.getByText('Reporting agent')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Revoke Reporting agent' })).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Change these in Settings' })).toBeTruthy();
  });

  it('offers a member only their own connections and no credentials', () => {
    render(
      <ConnectedAgentsPanel
        initial={state({
          viewer: { managesAgents: false },
          credentials: null,
          urls: { self: '/workspaces/ws/agents', settings: null },
          connections: [connection(true)],
        })}
      />,
    );

    expect(screen.getByRole('heading', { name: 'Your connections' })).toBeTruthy();
    expect(screen.queryByText('Service credentials with MCP access')).toBeNull();
    expect(screen.queryByRole('link', { name: 'Change these in Settings' })).toBeNull();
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
});

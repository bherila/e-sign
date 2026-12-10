import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import AgentsPanel, { type AgentSettingsState } from './AgentsPanel';

/**
 * "MCP access" shows what the server stored: it is saved as soon as it changes, a refusal leaves
 * it as it was, and the request is the body the settings route validates. What agents may send is
 * not here any more: it is per person and per credential.
 */

function state(mcpEnabled = true): AgentSettingsState {
  return {
    agents: { mcpEnabled },
    urls: {
      mcpAccess: '/workspaces/ws/settings/mcp',
      connectedAgents: '/workspaces/ws/agents',
    },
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

function toggle(): HTMLElement {
  return screen.getByRole('checkbox', { name: 'MCP access' });
}

beforeEach(() => {
  globalThis.fetch = jest.fn() as unknown as typeof fetch;
});

describe('AgentsPanel', () => {
  it('starts from the stored value and offers no workspace-wide send switch', () => {
    render(<AgentsPanel initial={state(true)} />);

    expect(toggle().getAttribute('aria-checked')).toBe('true');
    expect(screen.queryByRole('checkbox', { name: 'Agents may send envelopes' })).toBeNull();
    expect(screen.getAllByRole('checkbox')).toHaveLength(1);
    expect(screen.getByRole('link', { name: 'Connected agents' }).getAttribute('href')).toBe('/workspaces/ws/agents');
  });

  it('turns MCP access off through its own route', async () => {
    respond(200, state(false));

    render(<AgentsPanel initial={state(true)} />);
    fireEvent.click(toggle());

    await waitFor(() => expect(toggle().getAttribute('aria-checked')).toBe('false'));
    expect(screen.getByRole('status').textContent).toContain('as if it did not exist');

    const [url, init] = fetchMock().mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/workspaces/ws/settings/mcp');
    expect(init.method).toBe('PUT');
    expect(JSON.parse(init.body as string)).toEqual({ mcp_enabled: false });
  });

  it('keeps the stored value when the server refuses', async () => {
    respond(403, { message: 'This action is unauthorized.' });

    render(<AgentsPanel initial={state(true)} />);
    fireEvent.click(toggle());

    expect(await screen.findByRole('alert')).toHaveProperty('textContent', 'This action is unauthorized.');
    expect(toggle().getAttribute('aria-checked')).toBe('true');
  });
});

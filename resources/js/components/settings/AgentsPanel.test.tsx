import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import AgentsPanel, { type AgentSettingsState } from './AgentsPanel';

/**
 * Each switch shows what the server stored: it is saved as soon as it changes, a refusal leaves
 * it as it was, and the request is the body the settings route validates.
 */

function state(maySend: boolean, mcpEnabled = true): AgentSettingsState {
  return {
    agents: { maySend, mcpEnabled },
    urls: {
      agents: '/workspaces/ws/settings/agents',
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

function toggle(name = 'Agents may send envelopes'): HTMLElement {
  return screen.getByRole('checkbox', { name });
}

beforeEach(() => {
  globalThis.fetch = jest.fn() as unknown as typeof fetch;
});

describe('AgentsPanel', () => {
  it('starts from the stored values', () => {
    render(<AgentsPanel initial={state(false, true)} />);

    expect(toggle().getAttribute('aria-checked')).toBe('false');
    expect(toggle('MCP access').getAttribute('aria-checked')).toBe('true');
    expect(screen.getByRole('link', { name: 'Connected agents' }).getAttribute('href')).toBe('/workspaces/ws/agents');
  });

  it('saves a change through the settings route and shows what the server stored', async () => {
    respond(200, state(true));

    render(<AgentsPanel initial={state(false)} />);
    fireEvent.click(toggle());

    await waitFor(() => expect(toggle().getAttribute('aria-checked')).toBe('true'));
    expect(screen.getByRole('status').textContent).toContain('may now send');

    const [url, init] = fetchMock().mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/workspaces/ws/settings/agents');
    expect(init.method).toBe('PUT');
    expect(JSON.parse(init.body as string)).toEqual({ agents_may_send: true });
  });

  it('turns MCP access off through its own route', async () => {
    respond(200, state(false, false));

    render(<AgentsPanel initial={state(false, true)} />);
    fireEvent.click(toggle('MCP access'));

    await waitFor(() => expect(toggle('MCP access').getAttribute('aria-checked')).toBe('false'));
    expect(screen.getByRole('status').textContent).toContain('as if it did not exist');

    const [url, init] = fetchMock().mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/workspaces/ws/settings/mcp');
    expect(init.method).toBe('PUT');
    expect(JSON.parse(init.body as string)).toEqual({ mcp_enabled: false });
  });

  it('keeps the stored value when the server refuses', async () => {
    respond(403, { message: 'This action is unauthorized.' });

    render(<AgentsPanel initial={state(false)} />);
    fireEvent.click(toggle());

    expect(await screen.findByRole('alert')).toHaveProperty('textContent', 'This action is unauthorized.');
    expect(toggle().getAttribute('aria-checked')).toBe('false');
  });
});

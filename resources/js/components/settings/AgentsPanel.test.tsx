import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import AgentsPanel, { type AgentSettingsState } from './AgentsPanel';

/**
 * The switch shows what the server stored: it is saved as soon as it changes, a refusal leaves
 * it as it was, and the request is the body the settings route validates.
 */

function state(maySend: boolean): AgentSettingsState {
  return { agents: { maySend }, urls: { agents: '/workspaces/ws/settings/agents' } };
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
  return screen.getByRole('checkbox', { name: 'Agents may send envelopes' });
}

beforeEach(() => {
  globalThis.fetch = jest.fn() as unknown as typeof fetch;
});

describe('AgentsPanel', () => {
  it('starts from the stored value', () => {
    render(<AgentsPanel initial={state(false)} />);

    expect(toggle().getAttribute('aria-checked')).toBe('false');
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

  it('keeps the stored value when the server refuses', async () => {
    respond(403, { message: 'This action is unauthorized.' });

    render(<AgentsPanel initial={state(false)} />);
    fireEvent.click(toggle());

    expect(await screen.findByRole('alert')).toHaveProperty('textContent', 'This action is unauthorized.');
    expect(toggle().getAttribute('aria-checked')).toBe('false');
  });
});

import './bootstrap';

import { createRoot } from 'react-dom/client';

import ConnectedAgentsPanel, { type ConnectedAgentsState } from '@/components/agents/ConnectedAgentsPanel';
import { readJsonAttribute } from '@/lib/requestJson';

const mount = document.getElementById('connected-agents');

if (mount) {
  const state = readJsonAttribute<ConnectedAgentsState>(mount, 'data-agents');

  // A malformed value renders nothing rather than controls acting on a state nobody sent.
  if (state !== null && typeof state === 'object' && Array.isArray(state.connections) && state.mcp && state.urls) {
    createRoot(mount).render(<ConnectedAgentsPanel initial={state} />);
  }
}

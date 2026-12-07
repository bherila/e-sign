import './bootstrap';

import { createRoot } from 'react-dom/client';

import AgentsPanel, { type AgentSettingsState } from '@/components/settings/AgentsPanel';
import BrandingPanel, { type BrandingState } from '@/components/settings/BrandingPanel';
import { readJsonAttribute } from '@/lib/requestJson';

type SettingsState = BrandingState & AgentSettingsState;

const mount = document.getElementById('workspace-settings');

if (mount) {
  const state = readJsonAttribute<SettingsState>(mount, 'data-settings');

  // A malformed value renders nothing rather than a form acting on a state nobody sent.
  if (state !== null && typeof state === 'object' && state.branding && state.urls && state.agents) {
    createRoot(mount).render(
      <>
        <BrandingPanel initial={state} />
        <AgentsPanel initial={state} />
      </>,
    );
  }
}

import './bootstrap';

import { createRoot } from 'react-dom/client';

import BrandingPanel, { type BrandingState } from '@/components/settings/BrandingPanel';
import { readJsonAttribute } from '@/lib/requestJson';

const mount = document.getElementById('workspace-settings');

if (mount) {
  const state = readJsonAttribute<BrandingState>(mount, 'data-settings');

  // A malformed value renders nothing rather than a form acting on a state nobody sent.
  if (state !== null && typeof state === 'object' && state.branding && state.urls) {
    createRoot(mount).render(<BrandingPanel initial={state} />);
  }
}

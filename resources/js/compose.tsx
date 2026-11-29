import './bootstrap';

import { createRoot } from 'react-dom/client';

import ComposeAgreement, { type ComposePage } from '@/components/agreements/ComposeAgreement';
import { readJsonAttribute } from '@/lib/requestJson';

const mount = document.getElementById('compose-agreement');

if (mount) {
  const page = readJsonAttribute<ComposePage>(mount, 'data-page');

  if (page !== null && typeof page === 'object' && page.urls && (page.mode === 'create' || page.draft)) {
    createRoot(mount).render(<ComposeAgreement page={page} />);
  }
}

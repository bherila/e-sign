import './bootstrap';

import { createRoot } from 'react-dom/client';

import AgreementDetail, { type AgreementPayload } from '@/components/agreements/AgreementDetail';
import { readJsonAttribute } from '@/lib/requestJson';

const mount = document.getElementById('agreement');

if (mount) {
  const payload = readJsonAttribute<AgreementPayload>(mount, 'data-agreement');

  if (payload !== null && typeof payload === 'object' && payload.envelope && payload.urls) {
    createRoot(mount).render(<AgreementDetail initial={payload} />);
  }
}

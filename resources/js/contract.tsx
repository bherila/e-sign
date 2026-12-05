import './bootstrap';

import { createRoot } from 'react-dom/client';

import ContractDetail, { type ContractPayload } from '@/components/contracts/ContractDetail';
import { readJsonAttribute } from '@/lib/requestJson';

const mount = document.getElementById('contract');

if (mount) {
  const payload = readJsonAttribute<ContractPayload>(mount, 'data-contract');

  if (payload !== null && typeof payload === 'object' && payload.contract && payload.sources) {
    createRoot(mount).render(<ContractDetail payload={payload} />);
  }
}

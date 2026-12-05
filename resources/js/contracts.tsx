import './bootstrap';

import { createRoot } from 'react-dom/client';

import ContractList, { type ContractListPage } from '@/components/contracts/ContractList';
import { readJsonAttribute } from '@/lib/requestJson';

const mount = document.getElementById('contracts');

if (mount) {
  const page = readJsonAttribute<ContractListPage>(mount, 'data-page');

  if (page !== null && typeof page === 'object' && typeof page.listUrl === 'string') {
    createRoot(mount).render(<ContractList page={page} />);
  }
}

import './bootstrap';

import { createRoot } from 'react-dom/client';

import ContractImportForm, { type ContractImportPage } from '@/components/contracts/ContractImportForm';
import { readJsonAttribute } from '@/lib/requestJson';

const mount = document.getElementById('contract-import');

if (mount) {
  const page = readJsonAttribute<ContractImportPage>(mount, 'data-page');

  if (page !== null && typeof page === 'object' && typeof page.importUrl === 'string' && Array.isArray(page.contracts)) {
    createRoot(mount).render(<ContractImportForm page={page} />);
  }
}

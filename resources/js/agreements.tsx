import './bootstrap';

import { createRoot } from 'react-dom/client';

import AgreementList, { type AgreementListPage } from '@/components/agreements/AgreementList';
import { readJsonAttribute } from '@/lib/requestJson';

const mount = document.getElementById('agreements');

if (mount) {
  const page = readJsonAttribute<AgreementListPage>(mount, 'data-page');

  if (page !== null && typeof page === 'object' && typeof page.listUrl === 'string') {
    createRoot(mount).render(<AgreementList page={page} />);
  }
}

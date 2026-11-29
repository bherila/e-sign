import { createRoot } from 'react-dom/client';

import Navbar from '@/components/navbar';

const mount = document.getElementById('navbar');
if (mount) {
  const authenticated = (mount.getAttribute('data-authenticated') || 'false') === 'true';
  const appName = mount.getAttribute('data-app-name') ?? '';
  createRoot(mount).render(<Navbar authenticated={authenticated} appName={appName} />);
}

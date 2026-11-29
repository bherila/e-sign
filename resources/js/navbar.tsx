import { createRoot } from 'react-dom/client';

import Navbar, { type Navigation } from '@/components/navbar';

/**
 * The navigation is written by the server into an attribute. A malformed value degrades to an
 * anonymous navbar rather than a blank header.
 */
function parseNavigation(raw: string | null): Navigation {
  const fallback: Navigation = {
    productName: document.title || 'eSign',
    authenticated: false,
    userName: null,
    logoutUrl: null,
    workspaces: [],
    current: null,
  };

  if (!raw) {
    return fallback;
  }

  try {
    const parsed: unknown = JSON.parse(raw);

    return parsed !== null && typeof parsed === 'object' ? { ...fallback, ...(parsed as Partial<Navigation>) } : fallback;
  } catch {
    return fallback;
  }
}

const mount = document.getElementById('navbar');
if (mount) {
  createRoot(mount).render(<Navbar navigation={parseNavigation(mount.getAttribute('data-navigation'))} />);
}

import './bootstrap';

import { createRoot } from 'react-dom/client';

import HomeHero from '@/components/HomeHero';

const homeElement = document.getElementById('home');
if (homeElement) {
  const appName = homeElement.getAttribute('data-app-name') ?? '';

  createRoot(homeElement).render(
    <div className="max-w-6xl mx-auto px-4 py-8">
      <HomeHero appName={appName} />
    </div>,
  );
}

import { render, screen } from '@testing-library/react';

import HomeHero from './HomeHero';
import Navbar from './navbar';

/**
 * Staging acceptance B3: the chrome said "Application" and the home page "BWH eSign — Scaffold
 * only", whatever the deployment was called. Both now show the name the server hands them.
 */

beforeAll(() => {
  // jsdom has no `matchMedia`; the theme toggle reads it on mount.
  Object.defineProperty(window, 'matchMedia', {
    writable: true,
    value: (query: string): MediaQueryList =>
      ({
        matches: false,
        media: query,
        onchange: null,
        addEventListener: () => undefined,
        removeEventListener: () => undefined,
        addListener: () => undefined,
        removeListener: () => undefined,
        dispatchEvent: () => false,
      }) as MediaQueryList,
  });
});

describe('Navbar', () => {
  it('names the deployment, not a placeholder', () => {
    render(<Navbar authenticated={false} appName="Example eSign" />);

    expect(screen.getByRole('heading', { name: 'Example eSign' })).toBeInTheDocument();
    expect(screen.queryByText('Application')).not.toBeInTheDocument();
  });

  it('offers sign-in to a visitor and the workspaces to a signed-in person', () => {
    const { rerender } = render(<Navbar authenticated={false} appName="Example eSign" />);
    expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');

    rerender(<Navbar authenticated appName="Example eSign" />);
    expect(screen.getByRole('link', { name: 'Workspaces' })).toHaveAttribute('href', '/dashboard');
  });
});

describe('HomeHero', () => {
  it('uses the deployment name and no longer claims to be a scaffold', () => {
    render(<HomeHero appName="Example eSign" />);

    expect(screen.getByRole('heading', { level: 1, name: 'Example eSign' })).toBeInTheDocument();
    expect(screen.queryByText(/scaffold/i)).not.toBeInTheDocument();
    expect(screen.queryByText(/BWH eSign/)).not.toBeInTheDocument();
  });
});

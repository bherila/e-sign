import { fireEvent, render, screen } from '@testing-library/react';

import Navbar, { type Navigation } from './navbar';

/**
 * Staging acceptance B3: the chrome said "Application" whatever the deployment was called. It
 * now shows the name the server hands it, and for a signed-in person only the sections the
 * server composed from their memberships.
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

const guest: Navigation = {
  productName: 'Example eSign',
  authenticated: false,
  userName: null,
  logoutUrl: null,
  workspaces: [],
  current: null,
};

const member: Navigation = {
  productName: 'Example eSign',
  authenticated: true,
  userName: 'Example Owner',
  logoutUrl: '/logout',
  workspaces: [{ publicId: '01JEXAMPLEWORKSPACE0000000', name: 'Example Workspace', homeUrl: '/workspaces/x/members' }],
  current: {
    publicId: '01JEXAMPLEWORKSPACE0000000',
    name: 'Example Workspace',
    links: [{ label: 'Members', url: '/workspaces/x/members', active: true }],
  },
};

describe('Navbar', () => {
  it('names the deployment, not a placeholder', () => {
    render(<Navbar navigation={guest} />);

    expect(screen.getByRole('link', { name: 'Example eSign' })).toHaveAttribute('href', '/');
    expect(screen.queryByText('Application')).not.toBeInTheDocument();
  });

  it('offers sign-in to a visitor', () => {
    render(<Navbar navigation={guest} />);

    expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
    expect(screen.queryByRole('button', { name: 'Sign out' })).not.toBeInTheDocument();
  });

  it('offers a signed-in person their workspace, its sections and sign-out', () => {
    render(<Navbar navigation={member} />);

    expect(screen.getByRole('button', { name: /Workspace: Example Workspace/ })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Members' })).toHaveAttribute('aria-current', 'page');
    expect(screen.getByRole('button', { name: 'Sign out' })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Sign in' })).not.toBeInTheDocument();
  });

  // The switcher's heading crashed the menu on open (a Base UI group label outside its group),
  // and the error unmounted the whole bar.
  it('opens the workspace switcher without losing the bar', async () => {
    render(<Navbar navigation={member} />);

    fireEvent.click(screen.getByRole('button', { name: /Workspace: Example Workspace/ }));

    expect(await screen.findByRole('group', { name: 'Workspaces' })).toBeInTheDocument();
    expect(screen.getByRole('menuitem', { name: /Example Workspace/ })).toBeInTheDocument();
    expect(screen.getByRole('menuitem', { name: 'All workspaces' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Example eSign' })).toBeInTheDocument();
  });
});

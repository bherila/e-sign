import { Check, ChevronsUpDown, Laptop, LogOut, Moon, Sun } from 'lucide-react';
import * as React from 'react';
import { useEffect, useState } from 'react';

import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuGroupLabel,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

export interface NavigationLink {
  label: string;
  url: string;
  active: boolean;
}

export interface NavigationWorkspace {
  publicId: string;
  name: string;
  homeUrl: string;
}

/**
 * Composed on the server by App\Http\View\AppNavigation from membership rows. There is
 * deliberately no `isAdmin`: authority is a workspace membership, so the chrome only lists the
 * sections the person's role in the current workspace admits them to.
 */
export interface Navigation {
  productName: string;
  authenticated: boolean;
  userName: string | null;
  logoutUrl: string | null;
  workspaces: NavigationWorkspace[];
  current: { publicId: string; name: string; logoUrl?: string | null; links: NavigationLink[] } | null;
}

interface NavbarProps {
  navigation: Navigation;
}

type ThemeMode = 'system' | 'dark' | 'light';

function applyTheme(mode: ThemeMode): void {
  const root = document.documentElement;
  const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
  const isDark = mode === 'dark' || (mode === 'system' && prefersDark);
  root.classList.toggle('dark', isDark);
}

function readTheme(): ThemeMode {
  try {
    const saved = localStorage.getItem('theme');

    return saved === 'dark' || saved === 'light' ? saved : 'system';
  } catch {
    return 'system';
  }
}

function csrfToken(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

const THEME_OPTIONS: { mode: ThemeMode; label: string; Icon: typeof Laptop }[] = [
  { mode: 'system', label: 'System theme', Icon: Laptop },
  { mode: 'dark', label: 'Dark theme', Icon: Moon },
  { mode: 'light', label: 'Light theme', Icon: Sun },
];

function ThemeToggle() {
  const [theme, setTheme] = useState<ThemeMode>(readTheme);

  useEffect(() => {
    applyTheme(theme);
    try {
      localStorage.setItem('theme', theme);
    } catch {
      // A private window may refuse storage; the theme still applies for this page.
    }
  }, [theme]);

  useEffect(() => {
    const mq = window.matchMedia('(prefers-color-scheme: dark)');
    const onChange = () => {
      if (readTheme() === 'system') applyTheme('system');
    };
    mq.addEventListener('change', onChange);
    return () => mq.removeEventListener('change', onChange);
  }, []);

  return (
    <div className='inline-flex items-center overflow-hidden rounded-md border border-gray-200 dark:border-[#3E3E3A]' role='group' aria-label='Colour theme'>
      {THEME_OPTIONS.map(({ mode, label, Icon }) => (
        <button
          key={mode}
          type='button'
          onClick={() => setTheme(mode)}
          className={`px-2 py-1.5 hover:bg-gray-50 dark:hover:bg-[#1f1f1e] ${
            theme === mode ? 'bg-gray-900 text-white dark:bg-[#262625] dark:text-gray-50' : 'text-gray-500 dark:text-gray-400'
          }`}
          title={label}
          aria-label={label}
          aria-pressed={theme === mode}
        >
          <Icon className='w-4 h-4' />
        </button>
      ))}
    </div>
  );
}

function WorkspaceSwitcher({ navigation }: NavbarProps) {
  const { workspaces, current } = navigation;

  if (workspaces.length === 0) {
    return null;
  }

  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        className='inline-flex max-w-[14rem] items-center gap-1 rounded-md border border-gray-200 px-2 py-1.5 text-sm hover:bg-gray-50 dark:border-[#3E3E3A] dark:hover:bg-[#1f1f1e]'
        aria-label={current ? `Workspace: ${current.name}. Switch workspace` : 'Choose a workspace'}
      >
        {current?.logoUrl ? <img src={current.logoUrl} alt='' className='h-5 max-w-[4rem] object-contain' /> : null}
        <span className='truncate'>{current ? current.name : 'Choose a workspace'}</span>
        <ChevronsUpDown className='h-4 w-4 shrink-0 opacity-60' aria-hidden='true' />
      </DropdownMenuTrigger>
      <DropdownMenuContent align='start' className='min-w-[14rem]'>
        <DropdownMenuGroup>
          <DropdownMenuGroupLabel>Workspaces</DropdownMenuGroupLabel>
          {workspaces.map((workspace) => (
            <DropdownMenuItem key={workspace.publicId} onClick={() => window.location.assign(workspace.homeUrl)}>
              <span className='flex-1 truncate'>{workspace.name}</span>
              {current?.publicId === workspace.publicId ? <Check className='h-4 w-4' aria-label='current' /> : null}
            </DropdownMenuItem>
          ))}
        </DropdownMenuGroup>
        <DropdownMenuSeparator />
        <DropdownMenuItem onClick={() => window.location.assign('/dashboard?all=1')}>All workspaces</DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}

function SignOut({ logoutUrl, userName }: { logoutUrl: string; userName: string | null }) {
  return (
    <form method='POST' action={logoutUrl} className='flex items-center gap-2'>
      <input type='hidden' name='_token' value={csrfToken()} />
      {userName ? <span className='hidden lg:inline text-sm text-muted-foreground truncate max-w-[12rem]'>{userName}</span> : null}
      <button
        type='submit'
        className='inline-flex items-center gap-1 rounded-md px-2 py-1.5 text-sm hover:bg-gray-50 dark:hover:bg-[#1f1f1e]'
      >
        <LogOut className='h-4 w-4' aria-hidden='true' />
        <span>Sign out</span>
      </button>
    </form>
  );
}

export default function Navbar({ navigation }: NavbarProps) {
  const links = navigation.current?.links ?? [];

  return (
    <nav className='mx-auto max-w-7xl px-4 py-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-2' aria-label='Main'>
      <div className='flex flex-wrap items-center gap-x-5 gap-y-2 min-w-0'>
        <a href='/' className='select-none'>
          <span className='text-lg font-semibold tracking-tight'>{navigation.productName}</span>
        </a>
        {navigation.authenticated ? <WorkspaceSwitcher navigation={navigation} /> : null}
        {links.length > 0 ? (
          <ul className='flex flex-wrap items-center gap-x-4 gap-y-1 text-sm'>
            {links.map((link) => (
              <li key={link.url}>
                <a
                  className={`underline-offset-4 hover:underline ${link.active ? 'font-semibold underline' : ''}`}
                  href={link.url}
                  aria-current={link.active ? 'page' : undefined}
                >
                  {link.label}
                </a>
              </li>
            ))}
          </ul>
        ) : null}
      </div>

      <div className='flex items-center gap-3'>
        {navigation.authenticated && navigation.logoutUrl ? (
          <SignOut logoutUrl={navigation.logoutUrl} userName={navigation.userName} />
        ) : null}
        {!navigation.authenticated ? (
          <a className='text-sm underline-offset-4 hover:underline' href='/login'>
            Sign in
          </a>
        ) : null}
        <ThemeToggle />
      </div>
    </nav>
  );
}

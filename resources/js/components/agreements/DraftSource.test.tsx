import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import { navigate } from '@/lib/navigate';

import DraftSource, { type DraftSourceUrls } from './DraftSource';

jest.mock('@/lib/navigate', () => ({ navigate: jest.fn() }));

// PDF.js needs a real canvas and worker; the preview's own contract is what it is handed.
const loadPdf = jest.fn();
jest.mock('@/components/editor/pdfjs', () => ({ loadPdf: (...args: unknown[]) => loadPdf(...args) }));

/**
 * Writing the document instead of uploading it, against a mocked server: the variables the
 * source names become inputs, a saved draft unchanged is rendered by its id, an edited one by
 * its text, a refusal shows the engine's own lines, and a rendered document continues into the
 * same one-off template flow as an upload.
 */

const urls: DraftSourceUrls = {
  drafts: '/w/drafts',
  draftsStore: '/w/drafts',
  draft: '/w/drafts/__DRAFT__',
  draftsPreview: '/w/drafts/preview',
  draftsRender: '/w/drafts/render',
  templatesStore: '/w/templates',
  versions: '/w/templates/__TEMPLATE__/versions',
  editor: '/w/templates/__TEMPLATE__/versions/__VERSION__/editor',
  resume: '/w/agreements/new?oneoff=__TEMPLATE__',
};

const saved = {
  id: 'D1',
  name: 'Engagement letter',
  format: 'latex',
  source: 'Engagement for {{ client }} at {{ fee }}.',
  variables: ['client', 'fee'],
  created_by: null,
  updated_by: null,
  created_at: null,
  updated_at: null,
};

type Handler = (url: string, init?: RequestInit) => { status: number; body: unknown };

function mockFetch(handler: Handler): jest.Mock {
  const mock = jest.fn(async (input: string, init?: RequestInit) => {
    const { status, body } = handler(input, init);
    return {
      ok: status >= 200 && status < 300,
      status,
      text: async () => JSON.stringify(body),
      json: async () => body,
      blob: async () => ({ arrayBuffer: async () => (body instanceof Uint8Array ? body.buffer : new ArrayBuffer(0)) }),
    };
  });
  globalThis.fetch = mock as unknown as typeof fetch;
  return mock;
}

function bodyOf(fetch: jest.Mock, url: string): Record<string, unknown> {
  const call = fetch.mock.calls.find(([candidate, init]) => candidate === url && (init as RequestInit | undefined)?.method === 'POST');
  if (!call) throw new Error(`No POST to ${url}`);
  return JSON.parse((call[1] as RequestInit).body as string) as Record<string, unknown>;
}

function fill(label: string | RegExp, value: string): void {
  fireEvent.change(screen.getByLabelText(label), { target: { value } });
}

describe('DraftSource', () => {
  const assign = navigate as jest.Mock;

  beforeEach(() => assign.mockReset());

  it('renders a saved draft by its id and continues into the field editor', async () => {
    const fetch = mockFetch((url, init) => {
      if (url === '/w/drafts' && init?.method === 'GET') return { status: 200, body: { drafts: [saved] } };
      if (url === '/w/drafts/render') return { status: 201, body: { id: 'DOC1', title: 'Acme', status: 'ready', page_count: 1 } };
      if (url === '/w/templates') return { status: 201, body: { id: 'T9' } };
      if (url === '/w/templates/T9/versions') return { status: 201, body: { id: 'V9', version: 1 } };
      return { status: 404, body: {} };
    });

    render(<DraftSource urls={urls} formats={['markdown', 'latex']} />);

    await screen.findByRole('option', { name: 'Engagement letter' });
    fill('Start from', 'D1');

    expect(await screen.findByText('Client')).toBeInTheDocument();
    fill(/^Client/, 'Acme & Co');
    fill(/^Fee/, '$100');
    fill('Agreement title', 'Acme engagement');
    fireEvent.click(screen.getByRole('button', { name: 'Render and place fields' }));

    await waitFor(() => expect(assign).toHaveBeenCalled());

    expect(bodyOf(fetch, '/w/drafts/render')).toEqual({
      draft_id: 'D1',
      values: { client: 'Acme & Co', fee: '$100' },
      title: 'Acme engagement',
    });
    expect(bodyOf(fetch, '/w/templates/T9/versions')).toMatchObject({ document_id: 'DOC1' });
    expect(assign).toHaveBeenCalledWith(
      `/w/templates/T9/versions/1/editor?continue=${encodeURIComponent('/w/agreements/new?oneoff=T9')}`,
    );
  });

  it('renders an edited draft from its text, so the document does not claim to be the saved one', async () => {
    const fetch = mockFetch((url, init) => {
      if (url === '/w/drafts' && init?.method === 'GET') return { status: 200, body: { drafts: [saved] } };
      if (url === '/w/drafts/render') return { status: 422, body: { message: 'stop here', code: 'render_failed' } };
      return { status: 404, body: {} };
    });

    render(<DraftSource urls={urls} formats={['latex']} />);
    await screen.findByRole('option', { name: 'Engagement letter' });
    fill('Start from', 'D1');
    fill('LaTeX source', 'Hello {{ who }}');

    expect(screen.getByText('Changed since it was saved.')).toBeInTheDocument();
    fill(/^Who/, 'world');
    fill('Agreement title', 'Hello');
    fireEvent.click(screen.getByRole('button', { name: 'Render and place fields' }));

    await screen.findByText('stop here');
    expect(bodyOf(fetch, '/w/drafts/render')).toEqual({ format: 'latex', source: 'Hello {{ who }}', values: { who: 'world' }, title: 'Hello' });
  });

  it('asks for every variable before anything is sent', async () => {
    const fetch = mockFetch(() => ({ status: 200, body: { drafts: [] } }));

    render(<DraftSource urls={urls} formats={['markdown']} />);
    fill('Markdown source', '{{ client_name }} and {{ fee }}');
    fill(/^Client name/, 'Acme');
    fill('Agreement title', 'Acme');
    fireEvent.click(screen.getByRole('button', { name: 'Render and place fields' }));

    expect(await screen.findByText(/Fill in Fee\./)).toBeInTheDocument();
    expect(fetch.mock.calls.filter(([, init]) => (init as RequestInit | undefined)?.method === 'POST')).toHaveLength(0);
  });

  it('shows the engine’s own error lines when a preview fails', async () => {
    mockFetch((url) => {
      if (url === '/w/drafts/preview') {
        return {
          status: 422,
          body: { message: 'The draft could not be rendered: draft.tex:3: Undefined control sequence.', code: 'render_failed', details: { errors: ['draft.tex:3: Undefined control sequence.', '! Emergency stop.'] } },
        };
      }
      return { status: 200, body: { drafts: [] } };
    });

    render(<DraftSource urls={urls} formats={['latex']} />);
    fireEvent.click(screen.getByRole('button', { name: 'Preview PDF' }));

    expect(await screen.findByText(/Emergency stop/)).toBeInTheDocument();
  });

  it('draws the preview with PDF.js, not the browser’s PDF viewer, and offers it as a download', async () => {
    const pdfBytes = Uint8Array.from('%PDF-1.7 synthetic', (char) => char.charCodeAt(0));
    const renderPage = jest.fn(async () => undefined);
    loadPdf.mockResolvedValue({ pageCount: 2, pageSize: async () => ({ width: 612, height: 792 }), renderPage, destroy: jest.fn(async () => undefined) });
    URL.createObjectURL = jest.fn(() => 'blob:preview');
    URL.revokeObjectURL = jest.fn();
    mockFetch((url) => (url === '/w/drafts/preview' ? { status: 200, body: pdfBytes } : { status: 200, body: { drafts: [] } }));

    render(<DraftSource urls={urls} formats={['markdown']} />);
    fill('Markdown source', 'Hello');
    fill('Agreement title', 'Acme engagement');
    fireEvent.click(screen.getByRole('button', { name: 'Preview PDF' }));

    expect(await screen.findByRole('img', { name: 'Page 2' })).toBeInTheDocument();
    expect(document.querySelector('iframe')).toBeNull();
    expect(Array.from(loadPdf.mock.calls[0]?.[0] as Uint8Array)).toEqual(Array.from(pdfBytes));
    await waitFor(() => expect(renderPage).toHaveBeenCalledTimes(2));
    expect(screen.getByRole('link', { name: 'Download the preview' })).toHaveAttribute('download', 'Acme engagement (preview).pdf');
  });

  it('draws only the preview pages near the visible part of it', async () => {
    const observed: { target: Element; callback: IntersectionObserverCallback }[] = [];
    globalThis.IntersectionObserver = class {
      constructor(private readonly callback: IntersectionObserverCallback) {}
      observe(target: Element): void {
        observed.push({ target, callback: this.callback });
      }
      disconnect(): void {}
    } as unknown as typeof IntersectionObserver;

    try {
      const renderPage = jest.fn(async (..._args: unknown[]) => undefined);
      loadPdf.mockResolvedValue({ pageCount: 3, pageSize: async () => ({ width: 612, height: 792 }), renderPage, destroy: jest.fn(async () => undefined) });
      URL.createObjectURL = jest.fn(() => 'blob:preview');
      URL.revokeObjectURL = jest.fn();
      mockFetch((url) => (url === '/w/drafts/preview' ? { status: 200, body: new Uint8Array([37, 80, 68, 70]) } : { status: 200, body: { drafts: [] } }));

      render(<DraftSource urls={urls} formats={['markdown']} />);
      fill('Markdown source', 'Hello');
      fireEvent.click(screen.getByRole('button', { name: 'Preview PDF' }));
      await screen.findByRole('img', { name: 'Page 3' });

      expect(renderPage).not.toHaveBeenCalled();

      const first = observed.find(({ target }) => target.getAttribute('aria-label') === 'Page 1');
      act(() => first?.callback([{ isIntersecting: true, target: first.target } as unknown as IntersectionObserverEntry], {} as IntersectionObserver));

      await waitFor(() => expect(renderPage).toHaveBeenCalledTimes(1));
      expect(renderPage.mock.calls[0]?.[0]).toBe(1);
    } finally {
      delete (globalThis as { IntersectionObserver?: unknown }).IntersectionObserver;
    }
  });

  it('asks for a variable named like an Object method instead of failing', async () => {
    const fetch = mockFetch(() => ({ status: 200, body: { drafts: [] } }));

    render(<DraftSource urls={urls} formats={['markdown']} />);
    fill('Markdown source', 'Made by {{ constructor }}');
    fill('Agreement title', 'Acme');
    fireEvent.click(screen.getByRole('button', { name: 'Render and place fields' }));

    expect(await screen.findByText(/Fill in Constructor\./)).toBeInTheDocument();
    expect(screen.getByLabelText(/^Constructor/)).toHaveValue('');
    expect(fetch.mock.calls.filter(([, init]) => (init as RequestInit | undefined)?.method === 'POST')).toHaveLength(0);
  });

  it('shows the preflight’s reasons when the rendered PDF is refused', async () => {
    mockFetch((url) =>
      url === '/w/drafts/render'
        ? {
            status: 422,
            body: {
              message: 'The rendered PDF was not accepted for preparation.',
              errors: [{ code: 'page_count_exceeded', severity: 'reject', message: 'The PDF has 600 pages; the limit is 500.' }],
              document: { id: 'DOC2', status: 'preflight_failed' },
            },
          }
        : { status: 200, body: { drafts: [] } },
    );

    render(<DraftSource urls={urls} formats={['markdown']} />);
    fill('Markdown source', 'Hello');
    fill('Agreement title', 'Acme');
    fireEvent.click(screen.getByRole('button', { name: 'Render and place fields' }));

    expect(await screen.findByText('The rendered PDF was not accepted for preparation.')).toBeInTheDocument();
    expect(screen.getByText('The PDF has 600 pages; the limit is 500.')).toBeInTheDocument();
  });

  it('saves a new draft and then offers to save changes to it', async () => {
    const fetch = mockFetch((url, init) => {
      if (url === '/w/drafts' && init?.method === 'POST') {
        return { status: 201, body: { ...saved, id: 'D2', name: 'Letter', format: 'markdown', source: 'Hi {{ name }}', variables: ['name'] } };
      }
      return { status: 200, body: { drafts: [] } };
    });

    render(<DraftSource urls={urls} formats={['markdown']} />);
    fill('Draft name', 'Letter');
    fill('Markdown source', 'Hi {{ name }}');
    fireEvent.click(screen.getByRole('button', { name: 'Save as a draft' }));

    expect(await screen.findByText('Saved “Letter”.')).toBeInTheDocument();
    expect(bodyOf(fetch, '/w/drafts')).toEqual({ name: 'Letter', format: 'markdown', source: 'Hi {{ name }}' });
    expect(screen.getByRole('button', { name: 'Save changes' })).toBeDisabled();
  });
});

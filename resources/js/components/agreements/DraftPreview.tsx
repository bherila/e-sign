import { useEffect, useRef, useState } from 'react';

import type { LoadedPdfDocument } from '@/components/editor/pdfjs';

interface DraftPreviewProps {
  /** The rendered PDF. A copy goes to PDF.js, so the caller's bytes stay usable. */
  data: Uint8Array;
}

interface Loaded {
  pdf: LoadedPdfDocument;
  sizes: { width: number; height: number }[];
}

/**
 * A rendered draft, drawn page by page with the application's own PDF.js.
 *
 * Not an `<iframe>` of the PDF: the application's CSP has `object-src 'none'`, which turns off
 * the browser's built-in PDF viewer, and a `blob:` frame is outside `default-src 'self'`. PDF.js
 * draws onto canvases, which neither directive touches, and is what the field editor and the
 * signing page already use.
 */
export default function DraftPreview({ data }: DraftPreviewProps) {
  // State, not a ref: the pages observe it as their scroll root, so they need it while rendering.
  const [box, setBox] = useState<HTMLDivElement | null>(null);
  const [loaded, setLoaded] = useState<Loaded | null>(null);
  const [failed, setFailed] = useState(false);
  const [width, setWidth] = useState(640);

  useEffect(() => {
    const available = box?.clientWidth ?? 0;
    // Inside the scroll box's padding, and never wider than a page is legible at.
    if (available > 0) setWidth(Math.min(available - 32, 816));
  }, [box]);

  useEffect(() => {
    let cancelled = false;
    let pdf: LoadedPdfDocument | null = null;
    let released = false;
    const release = (): void => {
      if (pdf !== null && !released) {
        released = true;
        void pdf.destroy();
      }
    };

    setLoaded(null);
    setFailed(false);

    void (async () => {
      try {
        const { loadPdf } = await import('@/components/editor/pdfjs');
        pdf = await loadPdf(data.slice());
        const document = pdf;
        const sizes = await Promise.all(Array.from({ length: document.pageCount }, (_, index) => document.pageSize(index + 1)));

        if (cancelled) {
          release();
          return;
        }

        setLoaded({ pdf: document, sizes });
      } catch {
        if (!cancelled) setFailed(true);
      }
    })();

    return () => {
      cancelled = true;
      release();
    };
  }, [data]);

  return (
    <div ref={setBox} className='bg-muted grid max-h-[36rem] justify-items-center gap-4 overflow-y-auto rounded-md border p-4' role='region' aria-label='Preview of the rendered draft'>
      {failed ? (
        <p className='text-muted-foreground text-sm'>The preview could not be shown. Download it to read it.</p>
      ) : loaded === null ? (
        <p className='text-muted-foreground text-sm'>Opening the preview…</p>
      ) : (
        loaded.sizes.map((size, index) => (
          <PreviewPage key={index} pdf={loaded.pdf} page={index + 1} cssWidth={width} cssHeight={(width * size.height) / size.width} root={box} />
        ))
      )}
    </div>
  );
}

/** How far outside the scroll box a page is drawn ahead of time, and kept until released. */
const RASTER_MARGIN = '1200px 0px';

interface PreviewPageProps {
  pdf: LoadedPdfDocument;
  page: number;
  cssWidth: number;
  cssHeight: number;
  root: HTMLDivElement | null;
}

/**
 * One page, drawn only while it is near the visible part of the preview and released again
 * once it is well out of it, as the field editor's pages are (PageSurface). A long agreement
 * at device-pixel resolution would otherwise hold a backing store for every page at once. The
 * canvas keeps its CSS size throughout, so scrolling never jumps.
 */
function PreviewPage({ pdf, page, cssWidth, cssHeight, root }: PreviewPageProps) {
  const canvas = useRef<HTMLCanvasElement | null>(null);
  const [near, setNear] = useState(() => typeof IntersectionObserver === 'undefined');

  useEffect(() => {
    const element = canvas.current;
    if (element === null || typeof IntersectionObserver === 'undefined') return;

    const observer = new IntersectionObserver(
      (entries) => {
        for (const entry of entries) setNear(entry.isIntersecting);
      },
      { root, rootMargin: RASTER_MARGIN },
    );

    observer.observe(element);

    return () => observer.disconnect();
  }, [root]);

  useEffect(() => {
    const element = canvas.current;
    if (element === null) return;

    if (!near) {
      // Release the backing store; the CSS size keeps the layout identical.
      element.width = 0;
      element.height = 0;
      return;
    }

    // A superseded render rejects as a cancellation; any other failure leaves a blank page,
    // and the download is still there.
    pdf.renderPage(page, element, cssWidth, cssHeight, window.devicePixelRatio > 0 ? window.devicePixelRatio : 1).catch(() => undefined);
  }, [pdf, page, near, cssWidth, cssHeight]);

  return (
    <canvas
      ref={canvas}
      aria-label={`Page ${page}`}
      role='img'
      className='block bg-white shadow-sm ring-1 ring-black/10'
      style={{ width: `${cssWidth}px`, height: `${cssHeight}px` }}
    />
  );
}

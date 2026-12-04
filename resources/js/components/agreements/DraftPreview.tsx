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
  const box = useRef<HTMLDivElement | null>(null);
  const [loaded, setLoaded] = useState<Loaded | null>(null);
  const [failed, setFailed] = useState(false);
  const [width, setWidth] = useState(640);

  useEffect(() => {
    const available = box.current?.clientWidth ?? 0;
    // Inside the scroll box's padding, and never wider than a page is legible at.
    if (available > 0) setWidth(Math.min(available - 32, 816));
  }, []);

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
    <div ref={box} className='bg-muted grid max-h-[36rem] justify-items-center gap-4 overflow-y-auto rounded-md border p-4' role='region' aria-label='Preview of the rendered draft'>
      {failed ? (
        <p className='text-muted-foreground text-sm'>The preview could not be shown. Download it to read it.</p>
      ) : loaded === null ? (
        <p className='text-muted-foreground text-sm'>Opening the preview…</p>
      ) : (
        loaded.sizes.map((size, index) => (
          <PreviewPage key={index} pdf={loaded.pdf} page={index + 1} cssWidth={width} cssHeight={(width * size.height) / size.width} />
        ))
      )}
    </div>
  );
}

function PreviewPage({ pdf, page, cssWidth, cssHeight }: { pdf: LoadedPdfDocument; page: number; cssWidth: number; cssHeight: number }) {
  const canvas = useRef<HTMLCanvasElement | null>(null);

  useEffect(() => {
    const element = canvas.current;
    if (element === null) return;

    // A superseded render rejects as a cancellation; any other failure leaves a blank page,
    // and the download is still there.
    pdf.renderPage(page, element, cssWidth, cssHeight, window.devicePixelRatio > 0 ? window.devicePixelRatio : 1).catch(() => undefined);
  }, [pdf, page, cssWidth, cssHeight]);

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

/**
 * PDF.js, served entirely from this origin.
 *
 * Three things are load-bearing here:
 *
 * 1. **No CDN, at all.** `pdfjs-dist` is a normal runtime dependency; the worker is a `?url`
 *    import, so Vite emits it into `public/build` and the browser fetches it from this host;
 *    and the four runtime resource directories are copied to `public/vendor/pdfjs` by the
 *    plugin in `vite.config.ts`. Leaving any of these unset makes PDF.js fall back to its
 *    published CDN, which AGENTS.md forbids on preparation and signing pages.
 * 2. **The worker is real.** Running PDF.js on the main thread ("fake worker") parses a
 *    multi-megabyte PDF on the UI thread and makes dragging a field stutter, and it is what
 *    happens silently when `workerSrc` is wrong. It is set here, once.
 * 3. **The raster is fitted to the server's geometry, never the other way round.** Field
 *    rectangles are validated against the displayed page size in the preflight report, so
 *    that report — not the viewport PDF.js computes — decides how big a page is. `renderPage`
 *    takes the CSS size the caller derived from `PageTransform` and scales the viewport to
 *    fill it exactly. If the two ever disagreed, the overlay would still line up with the
 *    coordinates the document is stored in.
 *
 * This module is imported dynamically (`await import("./pdfjs")`), so the ~1 MB of PDF.js
 * stays out of the editor's first chunk and off every other page in the application.
 */

import * as pdfjs from "pdfjs-dist";
import workerUrl from "pdfjs-dist/build/pdf.worker.min.mjs?url";
import type { TextContent } from "pdfjs-dist/types/src/display/api";

import { PDFJS_ASSET_BASE } from "./pdfjsAssets";

pdfjs.GlobalWorkerOptions.workerSrc = workerUrl;

export interface LoadedPdf {
  pageCount: number;
  /**
   * Draw one page into a canvas at the given CSS size and device pixel ratio.
   *
   * Resolves when the page is on the canvas. Rejects with a `RenderingCancelledException` if
   * a later call for the same page superseded it, which the caller treats as "not an error".
   */
  renderPage(
    pageNumber: number,
    canvas: HTMLCanvasElement,
    cssWidth: number,
    cssHeight: number,
    devicePixelRatio: number,
  ): Promise<void>;
  /**
   * Lay one page's text over its canvas: PDF.js's own text layer, transparent spans placed
   * where the glyphs are drawn, so the text can be selected and a screen reader reads it.
   *
   * The layer is built in a fresh child of `container` at the CSS size the canvas was drawn
   * at, so a re-render on resize replaces it rather than stacking a second copy. It is sized
   * in CSS pixels, not device pixels: the canvas is rasterised at the device pixel ratio, but
   * both occupy the same CSS box, and the browser maps that box to the screen.
   *
   * Resolves `true` when the page carries any text, and `false` when it carries none, which
   * is what a scanned page without recognised text looks like. Optional because only the
   * signing review asks for it; the field editor and the draft preview draw no text layer.
   */
  renderTextLayer?(
    pageNumber: number,
    container: HTMLElement,
    cssWidth: number,
    cssHeight: number,
  ): Promise<boolean>;
  destroy(): Promise<void>;
}

/** True when a rejection is PDF.js cancelling a superseded render rather than a failure. */
export function isRenderCancellation(error: unknown): boolean {
  return error instanceof Error && error.name === "RenderingCancelledException";
}

/** A loaded PDF that also reports each page's size, for a viewer that lays pages out itself. */
export interface LoadedPdfDocument extends LoadedPdf {
  /** The page's displayed size at scale 1, in PDF points. */
  pageSize(pageNumber: number): Promise<{ width: number; height: number }>;
}

/**
 * Load a PDF from a same-origin URL, or from bytes already in memory.
 *
 * Bytes are for a PDF the page fetched itself, such as a drafting preview: handing PDF.js a
 * `blob:` URL instead would be a fetch the application's `connect-src 'self'` refuses. PDF.js
 * transfers the buffer to its worker, so pass a copy if the caller keeps using it.
 */
export async function loadPdf(source: string | Uint8Array): Promise<LoadedPdfDocument> {
  const loadingTask = pdfjs.getDocument({
    ...(typeof source === "string"
      ? {
          url: source,
          // Same-origin, but the document endpoint is session-authenticated and streams
          // through the application; stating this keeps the request carrying the session
          // cookie whichever transport PDF.js picks.
          withCredentials: true,
        }
      : { data: source }),
    // Everything below is a local path. Unset, each of these falls back to a CDN URL.
    cMapUrl: `${PDFJS_ASSET_BASE}cmaps/`,
    cMapPacked: true,
    standardFontDataUrl: `${PDFJS_ASSET_BASE}standard_fonts/`,
    wasmUrl: `${PDFJS_ASSET_BASE}wasm/`,
    iccUrl: `${PDFJS_ASSET_BASE}iccs/`,
  });

  const pdf = await loadingTask.promise;
  const renders = new Map<number, { cancel(): void }>();
  // A page's text is read once and laid out again at each size, so a resize redraws the
  // layer without asking the worker to extract the same text a second time.
  const texts = new Map<number, Promise<TextContent>>();
  const textLayers = new Map<number, pdfjs.TextLayer>();
  const textGenerations = new Map<number, number>();

  return {
    pageCount: pdf.numPages,

    async pageSize(pageNumber): Promise<{ width: number; height: number }> {
      const viewport = (await pdf.getPage(pageNumber)).getViewport({ scale: 1 });

      return { width: viewport.width, height: viewport.height };
    },

    async renderPage(pageNumber, canvas, cssWidth, cssHeight, devicePixelRatio): Promise<void> {
      renders.get(pageNumber)?.cancel();

      const page = await pdf.getPage(pageNumber);
      const unscaled = page.getViewport({ scale: 1 });

      // The scale that makes the raster exactly fill the box the coordinate space says the
      // page occupies. Derived, not assumed equal to the editor's zoom.
      const scale = (cssWidth * devicePixelRatio) / unscaled.width;
      const viewport = page.getViewport({ scale });

      canvas.width = Math.max(1, Math.round(cssWidth * devicePixelRatio));
      canvas.height = Math.max(1, Math.round(cssHeight * devicePixelRatio));
      canvas.style.width = `${cssWidth}px`;
      canvas.style.height = `${cssHeight}px`;

      // `canvas` rather than `canvasContext`: PDF.js 6 documents the context parameter as
      // backwards compatibility only, and passing both is contradictory — it requires the
      // canvas to be null when the context is the one that must be used.
      const task = page.render({ canvas, viewport });
      renders.set(pageNumber, task);

      try {
        await task.promise;
      } finally {
        if (renders.get(pageNumber) === task) {
          renders.delete(pageNumber);
        }
      }
    },

    async renderTextLayer(pageNumber, container, cssWidth, cssHeight): Promise<boolean> {
      // Only the newest call for a page may put its layer on screen. A call that resolves
      // after a newer one started (a resize mid-layout) stops before touching the container.
      const generation = (textGenerations.get(pageNumber) ?? 0) + 1;
      textGenerations.set(pageNumber, generation);
      textLayers.get(pageNumber)?.cancel();
      textLayers.delete(pageNumber);

      const page = await pdf.getPage(pageNumber);
      let text = texts.get(pageNumber);

      if (text === undefined) {
        // Marked content keeps PDF.js's grouping, and lets it hide what the PDF tags as an
        // artifact (running headers, page numbers) from a screen reader, as its viewer does.
        text = page.getTextContent({ includeMarkedContent: true });
        texts.set(pageNumber, text);
        // A failed extraction is not remembered, so a retry asks again.
        void text.catch(() => texts.delete(pageNumber));
      }

      const textContent = await text;

      if (textGenerations.get(pageNumber) !== generation) {
        throw new pdfjs.AbortException("A newer text layer for this page superseded this one.");
      }

      // The same derivation as `renderPage`, at one CSS pixel per pixel: the layer has to fill
      // exactly the box the canvas fills.
      const unscaled = page.getViewport({ scale: 1 });
      const viewport = page.getViewport({ scale: cssWidth / unscaled.width });

      const layer = document.createElement("div");
      layer.className = "textLayer";
      // CSS pixels per PDF unit. PDF.js's stylesheet derives every span's font size from this
      // variable, which its own viewer sets on the page element.
      layer.style.setProperty("--total-scale-factor", String(viewport.scale * viewport.userUnit));
      container.replaceChildren(layer);

      const textLayer = new pdfjs.TextLayer({ textContentSource: textContent, container: layer, viewport });
      // PDF.js lays the layer out in the page's unrotated orientation and turns it with CSS
      // (`data-main-rotation`), so on a quarter-turned page its width is the displayed height.
      // Stated in pixels rather than left to PDF.js's `round()` expression, so the layer is
      // exactly the size of the canvas beneath it in every browser.
      const quarterTurn = viewport.rotation % 180 !== 0;
      layer.style.width = `${quarterTurn ? cssHeight : cssWidth}px`;
      layer.style.height = `${quarterTurn ? cssWidth : cssHeight}px`;
      textLayers.set(pageNumber, textLayer);

      try {
        await textLayer.render();
      } finally {
        if (textLayers.get(pageNumber) === textLayer) {
          textLayers.delete(pageNumber);
        }
      }

      return textLayer.textContentItemsStr.some((item) => item.trim() !== "");
    },

    async destroy(): Promise<void> {
      for (const render of renders.values()) {
        render.cancel();
      }

      renders.clear();

      for (const textLayer of textLayers.values()) {
        textLayer.cancel();
      }

      textLayers.clear();
      texts.clear();
      // The loading task owns the worker; destroying it tears down the document and the
      // worker together, which `PDFDocumentProxy` alone does not.
      await loadingTask.destroy();
    },
  };
}

import { useCallback, useEffect, useMemo, useRef, useState } from "react";

import {
  type PageGeometry,
  PageTransform,
  parsePageGeometry,
} from "@/components/editor/PageTransform";
import type { LoadedPdf } from "@/components/editor/pdfjs";
import type { FieldDefinition } from "@/schema/fieldSchema";

import type { FieldValue, SigningDocument, SigningPayload } from "./types";

/**
 * The document, rendered locally, with every field drawn where it actually sits.
 *
 * Two things are reused from the field editor rather than rewritten, and both are reuse of
 * the load-bearing kind:
 *
 * - **`PageTransform`.** It is the one place screen pixels become points, and
 *   `docs/preparation/coordinate-space.md` defines exactly one coordinate space. A signing
 *   page with its own conversion would be a second opinion about where a signature box is,
 *   and the two would disagree in precisely the cases that matter — a rotated page, a CropBox
 *   offset from the MediaBox. The geometry comes from the same preflight report the server
 *   validates rectangles against, so "the box is here" means one thing everywhere.
 * - **`loadPdf`.** PDF.js is configured there with a real worker and four local resource
 *   paths; leaving any of them unset makes the library fall back to its published CDN, which
 *   AGENTS.md forbids on this page above all others.
 *
 * ## What the overlay shows
 *
 * Every field, not only this signer's. A person is entitled to see the whole agreement,
 * including what another party will fill in — and a signature bound to a material digest
 * covering values the signer was never shown would be a signature on unseen text. Fields
 * belonging to somebody else are greyed and non-interactive; the signer's own are outlined
 * and act as links to the corresponding control below.
 *
 * The PDF is imported lazily, so a page that fails before it gets here never downloads a
 * megabyte of renderer to say so.
 *
 * ## Whether the agreement is on screen
 *
 * `onAvailabilityChange` tells the signing page whether every page of the agreement is
 * actually displayed: the document set loaded, the geometry was readable, and each page's
 * last render finished. Until it says `true` the page keeps assent disabled, because an
 * agreement that failed to load, or whose second page did not draw, is one the signer has
 * not been shown. A failure is reported in place with a Retry button — for the whole
 * document, or for the one page — rather than left for the signer to notice a blank canvas.
 */
export interface DocumentReviewProps {
  payload: SigningPayload;
  fields: FieldDefinition[];
  values: Readonly<Record<string, FieldValue>>;
  ownFieldIds: readonly string[];
  onFocusField: (fieldId: string) => void;
  /** Called with `true` once every page is displayed, and `false` whenever one is not. */
  onAvailabilityChange?: (available: boolean) => void;
}

type PageStatus = "rendering" | "rendered" | "failed";

export function DocumentReview({
  payload,
  fields,
  values,
  ownFieldIds,
  onFocusField,
  onAvailabilityChange,
}: DocumentReviewProps) {
  const [pdf, setPdf] = useState<LoadedPdf | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [attempt, setAttempt] = useState<number>(0);
  const [pageStatus, setPageStatus] = useState<Readonly<Record<number, PageStatus>>>({});
  const [width, setWidth] = useState<number>(0);
  // State, not a ref: a failed load unmounts the page list and a retry mounts a new one, and the
  // width must be measured on whichever element is mounted now.
  const [container, setContainer] = useState<HTMLDivElement | null>(null);

  const geometries = useMemo<PageGeometry[]>(() => {
    try {
      return payload.pages.map(parsePageGeometry);
    } catch {
      // A page this application cannot describe is a page it must not draw field boxes on.
      // Reporting it is the honest outcome; guessing a page size would put every field on
      // that page in the wrong place.
      return [];
    }
  }, [payload.pages]);

  useEffect(() => {
    const element = container;

    if (element === null) {
      return;
    }

    const measure = (): void => setWidth(element.clientWidth);
    measure();

    if (typeof ResizeObserver === "undefined") {
      window.addEventListener("resize", measure);

      return () => window.removeEventListener("resize", measure);
    }

    const observer = new ResizeObserver(measure);
    observer.observe(element);

    return () => observer.disconnect();
  }, [container]);

  useEffect(() => {
    let cancelled = false;
    let loaded: LoadedPdf | null = null;

    void (async () => {
      try {
        const { loadPdf } = await import("@/components/editor/pdfjs");
        const { loadPdfSet } = await import("@/components/editor/pdfSet");
        // Every document of the envelope, in order, read as one run of pages (issue #163).
        const urls = payload.documents.length > 0 ? payload.documents.map((document) => document.url) : [payload.urls.document];
        loaded = await loadPdfSet(urls, loadPdf);

        if (cancelled) {
          await loaded.destroy();

          return;
        }

        setPdf(loaded);
      } catch {
        if (!cancelled) {
          setError(
            "The document could not be displayed, so you cannot sign it yet. Try again; if it keeps happening, reload the page and tell the sender.",
          );
        }
      }
    })();

    return () => {
      cancelled = true;
      void loaded?.destroy();
    };
  }, [payload.urls.document, payload.documents, attempt]);

  const available =
    pdf !== null &&
    error === null &&
    geometries.length > 0 &&
    geometries.every((geometry) => pageStatus[geometry.page] === "rendered");

  useEffect(() => {
    onAvailabilityChange?.(available);
  }, [available, onAvailabilityChange]);

  // Report "not displayed" on the way out too, so a page that stops showing the document
  // never leaves assent enabled behind it.
  useEffect(() => () => onAvailabilityChange?.(false), [onAvailabilityChange]);

  const reportPage = useCallback((page: number, status: PageStatus): void => {
    setPageStatus((current) => (current[page] === status ? current : { ...current, [page]: status }));
  }, []);

  if (error !== null) {
    return (
      <div className="text-destructive rounded-md border border-destructive/40 p-3 text-sm" role="alert">
        <p>{error}</p>
        <button
          type="button"
          onClick={() => {
            setPdf(null);
            setError(null);
            setPageStatus({});
            setAttempt((current) => current + 1);
          }}
          className="mt-3 inline-flex min-h-11 items-center justify-center rounded-md border border-black/20 px-4 text-base font-medium text-foreground dark:border-white/20"
        >
          Retry loading the document
        </button>
      </div>
    );
  }

  if (geometries.length === 0) {
    return (
      <p className="text-destructive rounded-md border border-destructive/40 p-3 text-sm" role="alert">
        This agreement's page geometry could not be read, so the fields cannot be shown in the
        right places. Do not sign; tell the sender.
      </p>
    );
  }

  return (
    <div ref={setContainer} className="space-y-6">
      {geometries.map((geometry) => (
        <ReviewPage
          key={geometry.page}
          geometry={geometry}
          availableWidth={width}
          pdf={pdf}
          fields={fields.filter((field) => field.page === geometry.page)}
          values={values}
          ownFieldIds={ownFieldIds}
          onFocusField={onFocusField}
          caption={pageCaption(payload.documents, geometry.page)}
          status={pageStatus[geometry.page] ?? "rendering"}
          onStatus={reportPage}
        />
      ))}
    </div>
  );
}

interface ReviewPageProps {
  geometry: PageGeometry;
  availableWidth: number;
  pdf: LoadedPdf | null;
  fields: FieldDefinition[];
  values: Readonly<Record<string, FieldValue>>;
  ownFieldIds: readonly string[];
  onFocusField: (fieldId: string) => void;
  caption: string;
  status: PageStatus;
  onStatus: (page: number, status: PageStatus) => void;
}

/**
 * "Page n" for a single document; for a set, the document the page belongs to and the page's
 * number within it, so a signer always knows which document they are reading (issue #163).
 */
function pageCaption(documents: readonly SigningDocument[], page: number): string {
  if (documents.length < 2) {
    return `Page ${page}`;
  }

  const owner = documents.find((document) => page >= document.first_page && page < document.first_page + document.page_count);

  return owner === undefined
    ? `Page ${page}`
    : `${owner.title} — page ${page - owner.first_page + 1} of ${owner.page_count} (document ${owner.position} of ${documents.length})`;
}

function ReviewPage({
  geometry,
  availableWidth,
  pdf,
  fields,
  values,
  ownFieldIds,
  onFocusField,
  caption,
  status,
  onStatus,
}: ReviewPageProps) {
  const canvas = useRef<HTMLCanvasElement | null>(null);
  const [attempt, setAttempt] = useState<number>(0);

  // Fit to width, never magnified past 1:1. A signer who wants it larger pinches — which the
  // page deliberately does not block — and a page blown up to fill a desktop monitor is
  // harder to read, not easier.
  const transform = useMemo<PageTransform>(() => {
    const base = new PageTransform(geometry, 1);
    const scale = availableWidth > 0 ? Math.min(1, base.fitWidthScale(availableWidth)) : 1;

    return base.withScale(scale);
  }, [geometry, availableWidth]);

  useEffect(() => {
    const element = canvas.current;

    if (element === null || pdf === null) {
      return;
    }

    let cancelled = false;

    // Every render, including a re-render on resize, reports the page as not yet displayed
    // until it finishes: the canvas is being redrawn, and what is on it is not yet the page.
    onStatus(geometry.page, "rendering");

    void (async () => {
      try {
        await pdf.renderPage(
          geometry.page,
          element,
          transform.cssWidth,
          transform.cssHeight,
          window.devicePixelRatio > 0 ? window.devicePixelRatio : 1,
        );

        if (!cancelled) {
          onStatus(geometry.page, "rendered");
        }
      } catch (cause) {
        const { isRenderCancellation } = await import("@/components/editor/pdfjs");

        // A cancellation means a newer render of this page superseded this one; that render
        // reports for itself. Anything else is a page the signer cannot see.
        if (!cancelled && !isRenderCancellation(cause)) {
          onStatus(geometry.page, "failed");
        }
      }
    })();

    return () => {
      cancelled = true;
    };
  }, [pdf, geometry.page, transform, attempt, onStatus]);

  return (
    <figure className="m-0">
      <div
        className="relative mx-auto bg-white shadow-sm ring-1 ring-black/10"
        style={{ width: `${transform.cssWidth}px`, height: `${transform.cssHeight}px` }}
      >
        <canvas
          ref={canvas}
          aria-hidden="true"
          className="absolute inset-0 block"
          style={{ width: `${transform.cssWidth}px`, height: `${transform.cssHeight}px` }}
        />

        {fields.map((field) => {
          const rect = transform.rectToScreen(field.rect);
          const mine = ownFieldIds.includes(field.id);
          const value = values[field.id] ?? null;

          return mine ? (
            <button
              key={field.id}
              type="button"
              onClick={() => onFocusField(field.id)}
              className="absolute rounded-sm border-2 border-dashed border-sky-600 bg-sky-500/10 text-left text-[10px] leading-none text-sky-900"
              style={{
                left: `${rect.left}px`,
                top: `${rect.top}px`,
                width: `${rect.width}px`,
                height: `${rect.height}px`,
              }}
            >
              <FieldMark value={value} label="Yours" />
            </button>
          ) : (
            <div
              key={field.id}
              aria-hidden="true"
              className="absolute rounded-sm border border-dashed border-black/25 bg-black/5 text-[10px] leading-none text-black/50"
              style={{
                left: `${rect.left}px`,
                top: `${rect.top}px`,
                width: `${rect.width}px`,
                height: `${rect.height}px`,
              }}
            >
              <FieldMark value={value} label="Another party" />
            </div>
          );
        })}
      </div>

      {status === "failed" ? (
        <div className="text-destructive mx-auto mt-2 rounded-md border border-destructive/40 p-3 text-sm" role="alert">
          <p>{caption} could not be displayed, so you cannot sign yet.</p>
          <button
            type="button"
            onClick={() => setAttempt((current) => current + 1)}
            aria-label={`Retry ${caption}`}
            className="mt-3 inline-flex min-h-11 items-center justify-center rounded-md border border-black/20 px-4 text-base font-medium text-foreground dark:border-white/20"
          >
            Retry this page
          </button>
        </div>
      ) : null}

      <figcaption className="text-muted-foreground mt-1 text-center text-xs tabular-nums">
        {caption}
      </figcaption>
    </figure>
  );
}

/** A field's current contents, drawn inside its box. Images render; text is clipped. */
function FieldMark({ value, label }: { value: FieldValue; label: string }) {
  if (typeof value === "string" && value.startsWith("data:image/")) {
    return <img src={value} alt="" className="h-full w-full object-contain" />;
  }

  if (typeof value === "string" && value !== "") {
    return <span className="block truncate p-0.5">{value}</span>;
  }

  if (value === true) {
    return <span className="block p-0.5">✓</span>;
  }

  return <span className="block truncate p-0.5 opacity-70">{label}</span>;
}

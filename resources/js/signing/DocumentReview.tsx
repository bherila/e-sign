import { useCallback, useEffect, useMemo, useRef, useState } from "react";

import {
  type PageGeometry,
  PageTransform,
  parsePageGeometry,
} from "@/components/editor/PageTransform";
import type { LoadedPdf } from "@/components/editor/pdfjs";
import { type FieldDefinition, fieldTypeLabel } from "@/schema/fieldSchema";

import type { FieldValue, SigningDocument, SigningParty, SigningPayload } from "./types";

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
 * ## What a screen reader reads
 *
 * The canvas is a raster and is hidden from assistive technology. Each page is a region named
 * "Page n of m" holding two things a screen reader can read, in this order:
 *
 * - **The page's text**, as PDF.js's text layer: transparent spans laid over the canvas at
 *   the glyphs' positions and scaled with it, so the same text can also be selected and
 *   copied. A page with no extractable text (a scan) says so beneath it.
 * - **The page's fields**, as a list in reading order (top to bottom, then left to right),
 *   each with its label, whose it is, and its current value: what the sender prefilled, what
 *   another party saved, and what this signer has entered. The signer's own fields are the
 *   buttons above; everybody else's are text. They are the values the boxes already draw,
 *   read from the same props, so a screen reader and a sighted reader are shown one thing.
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
          regionLabel={pageRegionLabel(payload.documents, geometry.page, geometries.length)}
          describeOwner={(field) =>
            fieldOwner(field, payload.recipient.schema_recipient_id, payload.parties)
          }
          serviceSuppliedFieldIds={payload.service_supplied_field_ids}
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
  /** The page region's accessible name: "Page n of m", or the set caption, which says as much. */
  regionLabel: string;
  /** Whose a field is, for a field that is not this signer's to fill in. */
  describeOwner: (field: FieldDefinition) => string;
  serviceSuppliedFieldIds: readonly string[];
  status: PageStatus;
  onStatus: (page: number, status: PageStatus) => void;
}

/** "Page n of m" for a single document; a set's caption already names both numbers. */
function pageRegionLabel(documents: readonly SigningDocument[], page: number, pageCount: number): string {
  return documents.length < 2 ? `Page ${page} of ${pageCount}` : pageCaption(documents, page);
}

/**
 * Whose a field is, for one the signer cannot edit: another party's, or one assigned to this
 * signer that the server does not let them write (a prefilled, read-only value).
 */
function fieldOwner(field: FieldDefinition, self: string, parties: readonly SigningParty[]): string {
  if (field.recipient_id === self) {
    return "your field, not editable here";
  }

  const party = parties.find((candidate) => candidate.schema_recipient_id === field.recipient_id);

  return party === undefined ? "another party's field" : `${party.name}'s field`;
}

/** The label a field is announced by: the one the sender gave it, or its type. */
function fieldLabel(field: FieldDefinition): string {
  return field.label ?? fieldTypeLabel(field.type);
}

/** A field's current value as words, for the text a screen reader reads beside the page. */
function describeValue(field: FieldDefinition, value: FieldValue, serviceSupplied: boolean): string {
  if (typeof value === "string" && value.startsWith("data:image/")) {
    return field.type === "initials" ? "initials added" : "signature added";
  }

  if (typeof value === "string" && value !== "") {
    return value;
  }

  if (value === true) {
    return "ticked";
  }

  if (serviceSupplied) {
    return "recorded by the service when signed";
  }

  return field.type === "checkbox" || field.type === "approval_checkmark" ? "not ticked" : "not filled in yet";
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
  regionLabel,
  describeOwner,
  serviceSuppliedFieldIds,
  status,
  onStatus,
}: ReviewPageProps) {
  const canvas = useRef<HTMLCanvasElement | null>(null);
  const textLayer = useRef<HTMLDivElement | null>(null);
  const [attempt, setAttempt] = useState<number>(0);
  // Whether the page has text a screen reader can read. Unknown until the layer is laid out.
  const [hasText, setHasText] = useState<boolean | null>(null);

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

  // The text layer follows the canvas: the same page, the same CSS size, laid out again on
  // every resize and retry. It is a reading aid and never part of "displayed": a page whose
  // text cannot be extracted still shows the signer the page, so it does not hold assent.
  useEffect(() => {
    const element = textLayer.current;

    if (element === null || pdf === null) {
      return;
    }

    let cancelled = false;

    void (async () => {
      try {
        const found =
          pdf.renderTextLayer === undefined
            ? false
            : await pdf.renderTextLayer(geometry.page, element, transform.cssWidth, transform.cssHeight);

        if (!cancelled) {
          setHasText(found);
        }
      } catch {
        // Superseded by a newer layout, which reports for itself; or failed, which leaves the
        // page with no readable text, and the note below says so.
        if (!cancelled) {
          setHasText(false);
        }
      }
    })();

    return () => {
      cancelled = true;
    };
  }, [pdf, geometry.page, transform, attempt]);

  // Reading order: top to bottom, then left to right, in the page's displayed orientation.
  const ordered = [...fields].sort((a, b) => a.rect.y - b.rect.y || a.rect.x - b.rect.x);

  return (
    <section aria-label={regionLabel} className="m-0">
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

        {/* PDF.js fills this with the page's text; React never renders children into it. */}
        <div ref={textLayer} className="absolute inset-0" />

        {ordered.length === 0 ? null : (
          <ul aria-label={`Fields on ${regionLabel}`} className="pointer-events-none absolute inset-0 m-0 list-none p-0">
            {ordered.map((field) => {
              const rect = transform.rectToScreen(field.rect);
              const mine = ownFieldIds.includes(field.id);
              const value = values[field.id] ?? null;
              const description = describeValue(field, value, serviceSuppliedFieldIds.includes(field.id));

              return (
                <li
                  key={field.id}
                  className="absolute"
                  style={{
                    left: `${rect.left}px`,
                    top: `${rect.top}px`,
                    width: `${rect.width}px`,
                    height: `${rect.height}px`,
                  }}
                >
                  {mine ? (
                    <button
                      type="button"
                      onClick={() => onFocusField(field.id)}
                      className="pointer-events-auto block h-full w-full rounded-sm border-2 border-dashed border-sky-600 bg-sky-500/10 text-left text-[10px] leading-none text-sky-900"
                    >
                      <span className="sr-only">{`${fieldLabel(field)}, your field: ${description}. Go to it.`}</span>
                      <span aria-hidden="true" className="block h-full w-full">
                        <FieldMark value={value} label="Yours" />
                      </span>
                    </button>
                  ) : (
                    <div className="h-full w-full rounded-sm border border-dashed border-black/25 bg-black/5 text-[10px] leading-none text-black/50">
                      <span className="sr-only">{`${fieldLabel(field)}, ${describeOwner(field)}: ${description}`}</span>
                      <span aria-hidden="true" className="block h-full w-full">
                        <FieldMark value={value} label="Another party" />
                      </span>
                    </div>
                  )}
                </li>
              );
            })}
          </ul>
        )}
      </div>

      {hasText === false ? (
        <p className="text-muted-foreground mx-auto mt-2 text-center text-xs">
          No text could be read from this page, so a screen reader cannot read it aloud and its
          text cannot be selected. It may be a scanned image; ask the sender for a copy you can
          read.
        </p>
      ) : null}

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

      <p className="text-muted-foreground mt-1 text-center text-xs tabular-nums">{caption}</p>
    </section>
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

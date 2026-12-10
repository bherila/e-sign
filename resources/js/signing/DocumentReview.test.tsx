import { act, render, screen, waitFor, within } from "@testing-library/react";

import { parseFieldSchema } from "@/schema/fieldSchema";

import fixtureJson from "../../../tests/Fixtures/schema/nda-two-signers.json";
import { DocumentReview } from "./DocumentReview";
import type { FieldValue, SigningPayload } from "./types";

/**
 * The review's reading path: what a screen reader is given in place of the canvas.
 *
 * PDF.js is mocked as the signing page's own tests mock it. The mock's text layer writes the
 * page's text into the container it is handed, which is what PDF.js's `TextLayer` does; the
 * layer's sizing and scaling against the real library are covered in `pdfjs.test.ts`.
 */

const loadPdfSet = jest.fn();
const renderPage = jest.fn();
const renderTextLayer = jest.fn();

jest.mock("@/components/editor/pdfjs", () => ({
  loadPdf: jest.fn(),
  isRenderCancellation: (error: unknown) =>
    error instanceof Error && error.name === "RenderingCancelledException",
}));
jest.mock("@/components/editor/pdfSet", () => ({
  loadPdfSet: (...args: unknown[]) => loadPdfSet(...args),
}));

const PAGE_TEXT: Record<number, string> = {
  1: "This Mutual Non-Disclosure Agreement is made between the parties named below.",
  2: "Signed by the parties on the dates written beside their signatures.",
};

const SIGNATURE = "data:image/png;base64,iVBORw0KGgo=";
const PAGE = { crop_box: [0, 0, 612, 792], rotation: 0, user_unit: 1, native_width: 612, native_height: 792 };

const schema = parseFieldSchema(fixtureJson);

function payload(overrides: Partial<SigningPayload> = {}): SigningPayload {
  return {
    envelope: { id: "env_1", title: "Synthetic NDA", state: "sent", sender: "Example Co", expires_at: null },
    recipient: { id: "rcp_1", name: "Pat Buyer", schema_recipient_id: "buyer", state: "active", designation: "signer" },
    parties: [
      { schema_recipient_id: "buyer", name: "Pat Buyer", role: "Buyer", designation: "signer", state: "active", is_you: true },
      {
        schema_recipient_id: "counterparty",
        name: "Example Counterparty",
        role: "Counterparty",
        designation: "signer",
        state: "pending",
        is_you: false,
      },
    ],
    document: { title: "Synthetic NDA", page_count: 2 },
    documents: [{ position: 1, title: "Synthetic NDA", first_page: 1, page_count: 2, url: "/sign/env_1/session/document" }],
    pages: [{ page: 1, ...PAGE }, { page: 2, ...PAGE }],
    field_schema: fixtureJson,
    own_field_ids: ["buyer_signature", "buyer_initials", "buyer_company", "buyer_confidentiality_ack"],
    required_signature_field_ids: ["buyer_signature", "buyer_initials"],
    service_supplied_field_ids: ["counterparty_signed_at"],
    values: {},
    reviewed: { material_values_sha256: "a".repeat(64), envelope_version: 3 },
    consent: { recorded_version: "2026-12-01", text_version: "2026-12-01", matches_recorded_version: true, html: "<p>Notice.</p>" },
    limits: { max_signature_image_bytes: 200_000, max_signature_image_width: 1200, max_signature_image_height: 400 },
    urls: {
      document: "/sign/env_1/session/document",
      values: "/sign/env_1/session/values",
      accept: "/sign/env_1/session/accept",
      decline: "/sign/env_1/session/decline",
      reload: "/sign/env_1/session",
    },
    buttons: { allow_decline: true, show_save_for_later: false },
    csrf_token: "csrf",
    ...overrides,
  };
}

const VALUES: Record<string, FieldValue> = {
  buyer_signature: SIGNATURE,
  buyer_printed_name: "Pat Buyer",
  buyer_company: "Example Buyer Ltd",
  agreement_effective_date: "2026-03-01",
};

/** A PDF whose pages render, and whose text layer writes each page's text, as PDF.js does. */
function pdfWithText(textless: readonly number[] = [], failing: readonly number[] = []): void {
  renderPage.mockResolvedValue(undefined);
  renderTextLayer.mockImplementation(async (page: number, container: HTMLElement) => {
    if (failing.includes(page)) {
      throw new Error(`text of page ${page} failed`);
    }

    const layer = document.createElement("div");
    layer.className = "textLayer";

    if (!textless.includes(page)) {
      const span = document.createElement("span");
      span.setAttribute("role", "presentation");
      span.textContent = PAGE_TEXT[page] ?? "";
      layer.append(span);
    }

    container.replaceChildren(layer);

    return !textless.includes(page);
  });
  loadPdfSet.mockResolvedValue({ pageCount: 2, renderPage, renderTextLayer, destroy: async () => undefined });
}

function review(onAvailabilityChange: (available: boolean) => void = () => undefined, values = VALUES) {
  return render(
    <DocumentReview
      payload={payload()}
      fields={schema.fields}
      values={values}
      ownFieldIds={payload().own_field_ids}
      onFocusField={() => undefined}
      onAvailabilityChange={onAvailabilityChange}
    />,
  );
}

function page(number: number): HTMLElement {
  return screen.getByRole("region", { name: `Page ${number} of 2` });
}

beforeEach(() => {
  loadPdfSet.mockReset();
  renderPage.mockReset();
  renderTextLayer.mockReset();
  jest.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(null);
});

afterEach(() => {
  jest.restoreAllMocks();
});

describe("the text of each page", () => {
  it("is exposed in a region named for the page, over a canvas a screen reader skips", async () => {
    pdfWithText();
    review();

    for (const number of [1, 2]) {
      const region = await screen.findByRole("region", { name: `Page ${number} of 2` });

      expect(await within(region).findByText(PAGE_TEXT[number]!)).toBeInTheDocument();
      expect(region.querySelector("canvas")).toHaveAttribute("aria-hidden", "true");
    }

    // The page's text belongs to its own page and no other.
    expect(within(page(1)).queryByText(PAGE_TEXT[2]!)).toBeNull();
    expect(within(page(2)).queryByText(PAGE_TEXT[1]!)).toBeNull();
  });

  it("is laid out at the size the canvas is drawn at", async () => {
    pdfWithText();
    review();

    await waitFor(() => expect(renderTextLayer).toHaveBeenCalledTimes(2));

    for (const number of [1, 2]) {
      const call = renderTextLayer.mock.calls.find(([calledPage]) => calledPage === number)!;
      const canvasCall = renderPage.mock.calls.find(([calledPage]) => calledPage === number)!;

      expect(call.slice(2)).toEqual([612, 792]);
      expect(call.slice(2)).toEqual(canvasCall.slice(2, 4));
      // The container is inside the page's own box, beside its canvas.
      expect((call[1] as HTMLElement).parentElement).toBe(page(number).querySelector("canvas")?.parentElement);
    }
  });

  it("is laid out again at the new size when the page is resized", async () => {
    const callbacks: ResizeObserverCallback[] = [];
    const original = globalThis.ResizeObserver;
    globalThis.ResizeObserver = class {
      constructor(callback: ResizeObserverCallback) {
        callbacks.push(callback);
      }
      observe(): void {}
      unobserve(): void {}
      disconnect(): void {}
    } as unknown as typeof ResizeObserver;

    try {
      pdfWithText();
      review();
      await within(await screen.findByRole("region", { name: "Page 1 of 2" })).findByText(PAGE_TEXT[1]!);

      // A phone-width column: half the page's width.
      const list = page(1).parentElement as HTMLElement;
      Object.defineProperty(list, "clientWidth", { configurable: true, value: 306 });
      act(() => callbacks.at(-1)?.([], {} as ResizeObserver));

      await waitFor(() => expect(renderTextLayer).toHaveBeenCalledWith(1, expect.any(HTMLElement), 306, 396));
      expect(renderTextLayer).toHaveBeenCalledWith(2, expect.any(HTMLElement), 306, 396);
      expect(renderPage).toHaveBeenCalledWith(1, expect.any(HTMLCanvasElement), 306, 396, expect.any(Number));
      // Replaced, not stacked: the page still reads its text once.
      expect(within(page(1)).getAllByText(PAGE_TEXT[1]!)).toHaveLength(1);
    } finally {
      globalThis.ResizeObserver = original;
    }
  });

  it("says when a page has no text to read, without holding back assent", async () => {
    pdfWithText([2], []);
    const availability = jest.fn();
    review(availability);

    expect(await within(await screen.findByRole("region", { name: "Page 2 of 2" })).findByText(/No text could be read from this page/)).toBeInTheDocument();
    expect(within(page(1)).queryByText(/No text could be read/)).toBeNull();
    await waitFor(() => expect(availability).toHaveBeenLastCalledWith(true));
  });

  it("treats a text layer that fails as a page without text, and still offers assent", async () => {
    pdfWithText([], [1]);
    const availability = jest.fn();
    review(availability);

    expect(await within(await screen.findByRole("region", { name: "Page 1 of 2" })).findByText(/No text could be read from this page/)).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Retry/ })).toBeNull();
    await waitFor(() => expect(availability).toHaveBeenLastCalledWith(true));
  });
});

describe("the values on each page", () => {
  it("exposes prefilled and other parties' values as text with their labels, beside their page", async () => {
    pdfWithText();
    review();

    const first = within(await screen.findByRole("list", { name: "Fields on Page 1 of 2" }));
    expect(first.getByText("Effective date, Example Counterparty's field: 2026-03-01")).toBeInTheDocument();

    const second = within(screen.getByRole("list", { name: "Fields on Page 2 of 2" }));
    expect(second.getByText("Buyer printed name, your field, not editable here: Pat Buyer")).toBeInTheDocument();
    expect(second.getByText("Counterparty signature, Example Counterparty's field: not filled in yet")).toBeInTheDocument();
    expect(second.getByText("Date signed, Example Counterparty's field: recorded by the service when signed")).toBeInTheDocument();
    expect(second.getByText("Job title, Example Counterparty's field: not filled in yet")).toBeInTheDocument();

    // Each list sits inside its own page's region.
    expect(page(1)).toContainElement(first.getByText(/^Effective date/));
    expect(page(2)).not.toContainElement(first.getByText(/^Effective date/));
  });

  it("names the signer's own boxes by label and current value, including a drawn signature", async () => {
    pdfWithText();
    review();

    const second = within(await screen.findByRole("region", { name: "Page 2 of 2" }));
    expect(second.getByRole("button", { name: "Buyer signature, your field: signature added. Go to it." })).toBeInTheDocument();
    expect(second.getByRole("button", { name: "Company, your field: Example Buyer Ltd. Go to it." })).toBeInTheDocument();

    const first = within(page(1));
    expect(first.getByRole("button", { name: "Initials, your field: not filled in yet. Go to it." })).toBeInTheDocument();
    expect(
      first.getByRole("button", { name: "Buyer acknowledges the confidentiality term, your field: not ticked. Go to it." }),
    ).toBeInTheDocument();
  });

  it("lists a page's fields in reading order, top to bottom and then left to right", async () => {
    pdfWithText();
    review();

    const items = within(await screen.findByRole("list", { name: "Fields on Page 2 of 2" })).getAllByRole("listitem");

    expect(items.map((item) => item.textContent?.split(",")[0])).toEqual([
      "Buyer signature",
      "Counterparty signature",
      "Buyer printed name",
      "Date signed",
      "Company",
      "Job title",
      "Notes",
    ]);
  });
});

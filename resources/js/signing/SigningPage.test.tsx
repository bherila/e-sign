import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";

import fixtureJson from "../../../tests/Fixtures/schema/nda-two-signers.json";
import { SigningPage } from "./SigningPage";
import type { ReviewedState, SigningPayload } from "./types";

/**
 * The signing page against a mocked server and a mocked PDF renderer.
 *
 * Three ways the page could offer assent on something the signer has not been shown, and the
 * refusal for each:
 *
 * - a field edited again while its save was in flight, acknowledged at the older value;
 * - a save refused because the agreement changed since the page loaded, which must leave the
 *   page holding the review it displayed rather than one for the new terms;
 * - an agreement, or one page of it, that failed to load or render.
 */

const loadPdfSet = jest.fn();
const renderPage = jest.fn();

jest.mock("@/components/editor/pdfjs", () => ({
  loadPdf: jest.fn(),
  isRenderCancellation: (error: unknown) =>
    error instanceof Error && error.name === "RenderingCancelledException",
}));
jest.mock("@/components/editor/pdfSet", () => ({
  loadPdfSet: (...args: unknown[]) => loadPdfSet(...args),
}));

const REVIEWED_A: ReviewedState = { material_values_sha256: "a".repeat(64), envelope_version: 3 };
const REVIEWED_B: ReviewedState = { material_values_sha256: "b".repeat(64), envelope_version: 5 };
const SIGNATURE = "data:image/png;base64,iVBORw0KGgo=";

const PAGE = { crop_box: [0, 0, 612, 792], rotation: 0, user_unit: 1, native_width: 612, native_height: 792 };

function payload(overrides: Partial<SigningPayload> = {}): SigningPayload {
  return {
    envelope: { id: "env_1", title: "Synthetic NDA", state: "sent", sender: "Example Co", expires_at: null },
    recipient: { id: "rcp_1", name: "Pat Buyer", schema_recipient_id: "buyer", state: "active", designation: "signer" },
    parties: [],
    document: { title: "Synthetic NDA", page_count: 2 },
    documents: [{ position: 1, title: "Synthetic NDA", first_page: 1, page_count: 2, url: "/sign/env_1/session/document" }],
    pages: [{ page: 1, ...PAGE }, { page: 2, ...PAGE }],
    field_schema: fixtureJson,
    own_field_ids: ["buyer_signature", "buyer_initials", "buyer_company", "buyer_confidentiality_ack"],
    required_signature_field_ids: ["buyer_signature", "buyer_initials"],
    service_supplied_field_ids: [],
    values: {
      buyer_signature: SIGNATURE,
      buyer_initials: SIGNATURE,
      buyer_printed_name: "Pat Buyer",
      agreement_effective_date: "2026-03-01",
    },
    reviewed: REVIEWED_A,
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

interface Deferred<T> {
  promise: Promise<T>;
  resolve: (value: T) => void;
  reject: (reason: unknown) => void;
}

function deferred<T>(): Deferred<T> {
  let resolve!: (value: T) => void;
  let reject!: (reason: unknown) => void;
  const promise = new Promise<T>((res, rej) => {
    resolve = res;
    reject = rej;
  });

  return { promise, resolve, reject };
}

function jsonResponse(status: number, body: unknown): Response {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
  } as Response;
}

function pdfThatRenders(failingPages: readonly number[] = []): void {
  renderPage.mockImplementation(async (page: number) => {
    if (failingPages.includes(page)) {
      throw new Error(`page ${page} failed`);
    }
  });
  loadPdfSet.mockResolvedValue({ pageCount: 2, renderPage, destroy: async () => undefined });
}

function signButton(): HTMLElement {
  return screen.getByRole("button", { name: "Sign this agreement" });
}

function tickConsent(): void {
  fireEvent.click(screen.getByLabelText(/I have read the notice above/));
  fireEvent.click(screen.getByLabelText(/I intend this to be my signature/));
}

function hiddenReview(): ReviewedState {
  const form = signButton().closest("form") as HTMLFormElement;

  return {
    material_values_sha256: (form.elements.namedItem("reviewed_material_sha256") as HTMLInputElement).value,
    envelope_version: Number((form.elements.namedItem("reviewed_envelope_version") as HTMLInputElement).value),
  };
}

async function documentDisplayed(): Promise<void> {
  await waitFor(() => expect(renderPage).toHaveBeenCalledTimes(2));
  await waitFor(() => expect(screen.queryByText(/has to be displayed above/)).toBeNull());
}

let fetchMock: jest.Mock;

beforeEach(() => {
  loadPdfSet.mockReset();
  renderPage.mockReset();
  fetchMock = jest.fn();
  globalThis.fetch = fetchMock as unknown as typeof fetch;
  // jsdom has no canvas; the signature pad and the page canvases draw into nothing.
  jest.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(null);
});

afterEach(() => {
  jest.restoreAllMocks();
});

describe("saving while editing", () => {
  it("keeps signing disabled when a field changed again while its save was in flight", async () => {
    pdfThatRenders();
    const reply = deferred<Response>();
    fetchMock.mockReturnValueOnce(reply.promise);

    render(<SigningPage payload={payload()} />);
    await documentDisplayed();

    fireEvent.click(screen.getByLabelText(/Buyer acknowledges the confidentiality term/));
    const company = screen.getByLabelText(/Your organisation/);
    fireEvent.change(company, { target: { value: "1000" } });
    fireEvent.click(screen.getByRole("button", { name: "Save what I have filled in" }));

    fireEvent.change(company, { target: { value: "10000" } });

    await act(async () => {
      reply.resolve(
        jsonResponse(200, {
          field_ids: ["buyer_confidentiality_ack", "buyer_company"],
          reviewed: REVIEWED_B,
        }),
      );
      await reply.promise;
    });

    expect(screen.getByText("1 unsaved change.")).toBeInTheDocument();
    expect(company).toHaveValue("10000");

    tickConsent();
    expect(signButton()).toBeDisabled();

    // The newer value goes out with the next save, quoting the review the first one returned.
    fetchMock.mockResolvedValueOnce(
      jsonResponse(200, {
        field_ids: ["buyer_company"],
        reviewed: { material_values_sha256: "c".repeat(64), envelope_version: 6 },
      }),
    );
    fireEvent.click(screen.getByRole("button", { name: "Save what I have filled in" }));

    await waitFor(() => expect(screen.getByText("Everything you have filled in is saved.")).toBeInTheDocument());
    expect(JSON.parse(fetchMock.mock.calls[1][1].body as string)).toEqual({
      values: { buyer_company: "10000" },
      reviewed_material_sha256: REVIEWED_B.material_values_sha256,
      reviewed_envelope_version: REVIEWED_B.envelope_version,
    });
    expect(signButton()).toBeEnabled();
  });
});

describe("clearing a saved optional value", () => {
  /** The fixture, with the effective date handed to the buyer as an optional field. */
  function schemaWithOptionalBuyerDate(): typeof fixtureJson {
    return {
      ...fixtureJson,
      fields: fixtureJson.fields.map((field) =>
        field.id === "agreement_effective_date"
          ? { ...field, recipient_id: "buyer", required: false, read_only: false }
          : field,
      ),
    };
  }

  function optionalPayload(values: SigningPayload["values"], reviewed: ReviewedState): SigningPayload {
    return payload({
      field_schema: schemaWithOptionalBuyerDate(),
      own_field_ids: [...payload().own_field_ids, "agreement_effective_date"],
      values,
      reviewed,
    });
  }

  it("sends a clear for an emptied text and date field, and the reloaded page shows them empty", async () => {
    pdfThatRenders();
    fetchMock.mockResolvedValueOnce(
      jsonResponse(200, { field_ids: ["buyer_company", "agreement_effective_date"], reviewed: REVIEWED_B }),
    );

    const { unmount } = render(
      <SigningPage
        payload={optionalPayload(
          { ...payload().values, buyer_company: "Example Co", agreement_effective_date: "2026-03-01" },
          REVIEWED_A,
        )}
      />,
    );
    await documentDisplayed();

    fireEvent.change(screen.getByLabelText(/Your organisation/), { target: { value: "" } });
    fireEvent.change(screen.getByLabelText(/^Effective date/), { target: { value: "" } });
    expect(screen.getByText("2 unsaved changes.")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: "Save what I have filled in" }));

    await waitFor(() => expect(screen.getByText("Everything you have filled in is saved.")).toBeInTheDocument());
    expect(JSON.parse(fetchMock.mock.calls[0][1].body as string)).toEqual({
      values: {},
      clear: ["buyer_company", "agreement_effective_date"],
      reviewed_material_sha256: REVIEWED_A.material_values_sha256,
      reviewed_envelope_version: REVIEWED_A.envelope_version,
    });
    // The acceptance quotes the review the clear returned.
    expect(hiddenReview()).toEqual(REVIEWED_B);

    // The reload: the server no longer holds either value.
    unmount();
    const { buyer_company: _company, agreement_effective_date: _date, ...rest } = {
      ...payload().values,
      buyer_company: "Example Co",
      agreement_effective_date: "2026-03-01",
    };
    render(<SigningPage payload={optionalPayload(rest, REVIEWED_B)} />);
    await documentDisplayed();

    expect(screen.getByLabelText(/Your organisation/)).toHaveValue("");
    expect(screen.getByLabelText(/^Effective date/)).toHaveValue("");
    expect(screen.getByText("Everything you have filled in is saved.")).toBeInTheDocument();
    expect(hiddenReview()).toEqual(REVIEWED_B);
  });

  it("shows the server's refusal when a required field is cleared, and keeps the clear unsaved", async () => {
    pdfThatRenders();
    const message = 'Field "buyer_company" is required, so its value cannot be cleared; enter a new value instead.';
    fetchMock.mockResolvedValueOnce(jsonResponse(422, { error: "field_required", message }));

    render(
      <SigningPage
        payload={payload({
          field_schema: {
            ...fixtureJson,
            fields: fixtureJson.fields.map((field) =>
              field.id === "buyer_company" ? { ...field, required: true } : field,
            ),
          },
          values: { ...payload().values, buyer_company: "Example Co" },
        })}
      />,
    );
    await documentDisplayed();

    fireEvent.change(screen.getByLabelText(/Your organisation/), { target: { value: "" } });
    fireEvent.click(screen.getByRole("button", { name: "Save what I have filled in" }));

    await waitFor(() => expect(screen.getByText(message)).toBeInTheDocument());
    expect(JSON.parse(fetchMock.mock.calls[0][1].body as string)).toMatchObject({
      values: {},
      clear: ["buyer_company"],
    });
    expect(screen.getByText("1 unsaved change.")).toBeInTheDocument();
    expect(hiddenReview()).toEqual(REVIEWED_A);
    tickConsent();
    expect(signButton()).toBeDisabled();
  });
});

describe("a save refused because the agreement changed", () => {
  it("sends the displayed review, adopts nothing, and holds assent until the page is reloaded", async () => {
    pdfThatRenders();
    fetchMock.mockResolvedValueOnce(
      jsonResponse(409, {
        error: "stale_review",
        reason: "material_values_moved",
        message: "This agreement was changed after you opened it, so nothing was saved.",
      }),
    );

    render(<SigningPage payload={payload()} />);
    await documentDisplayed();

    fireEvent.click(screen.getByLabelText(/Buyer acknowledges the confidentiality term/));
    fireEvent.click(screen.getByRole("button", { name: "Save what I have filled in" }));

    await waitFor(() =>
      expect(screen.getByRole("link", { name: "Reload and review the current version" })).toHaveAttribute(
        "href",
        "/sign/env_1/session",
      ),
    );

    expect(JSON.parse(fetchMock.mock.calls[0][1].body as string)).toEqual({
      values: { buyer_confidentiality_ack: true },
      reviewed_material_sha256: REVIEWED_A.material_values_sha256,
      reviewed_envelope_version: REVIEWED_A.envelope_version,
    });

    // The acceptance would still quote terms A, and the page will not offer it at all.
    expect(hiddenReview()).toEqual(REVIEWED_A);
    tickConsent();
    expect(signButton()).toBeDisabled();
    expect(screen.getByText(/This agreement has changed. Reload the page/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Save what I have filled in" })).toBeDisabled();

    // Further edits do not hide the way out: only a reload answers a stale review.
    fireEvent.click(screen.getByLabelText(/Buyer acknowledges the confidentiality term/));
    expect(screen.getByRole("link", { name: "Reload and review the current version" })).toBeInTheDocument();
    expect(signButton()).toBeDisabled();
  });

  it("offers assent again only once the reloaded page displays the current terms", async () => {
    pdfThatRenders();

    // The reload: terms B, rendered by the server with B's review.
    render(
      <SigningPage
        payload={payload({
          values: { ...payload().values, agreement_effective_date: "2026-03-03", buyer_confidentiality_ack: true },
          reviewed: REVIEWED_B,
        })}
      />,
    );

    expect(signButton()).toBeDisabled();
    await documentDisplayed();
    expect(screen.getAllByText("2026-03-03").length).toBeGreaterThan(0);

    tickConsent();
    expect(signButton()).toBeEnabled();
    expect(hiddenReview()).toEqual(REVIEWED_B);
  });
});

describe("the document has to be displayed", () => {
  const filled = (): SigningPayload =>
    payload({ values: { ...payload().values, buyer_confidentiality_ack: true } });

  it("disables assent when the document fails to load, and offers a retry", async () => {
    loadPdfSet.mockRejectedValueOnce(new Error("network"));

    render(<SigningPage payload={filled()} />);

    const retry = await screen.findByRole("button", { name: "Retry loading the document" });
    tickConsent();
    expect(signButton()).toBeDisabled();
    expect(screen.getByText(/whole agreement has to be displayed above before signing/)).toBeInTheDocument();

    pdfThatRenders();
    fireEvent.click(retry);

    await documentDisplayed();
    expect(signButton()).toBeEnabled();
  });

  it("measures the width of the page list mounted after a retry, not the one the failure removed", async () => {
    const observed: Element[] = [];
    const original = globalThis.ResizeObserver;
    globalThis.ResizeObserver = class {
      observe(element: Element): void {
        observed.push(element);
      }
      unobserve(): void {}
      disconnect(): void {}
    } as unknown as typeof ResizeObserver;

    try {
      loadPdfSet.mockRejectedValueOnce(new Error("network"));
      render(<SigningPage payload={filled()} />);

      const retry = await screen.findByRole("button", { name: "Retry loading the document" });
      pdfThatRenders();
      fireEvent.click(retry);
      await documentDisplayed();

      expect(observed.length).toBeGreaterThan(0);
      expect(observed.at(-1)?.isConnected).toBe(true);
    } finally {
      globalThis.ResizeObserver = original;
    }
  });

  it("disables assent when one page of a multi-page agreement fails to render", async () => {
    pdfThatRenders([2]);

    render(<SigningPage payload={filled()} />);

    const retry = await screen.findByRole("button", { name: "Retry Page 2" });
    expect(renderPage.mock.calls.map(([page]) => page as number).sort((a, b) => a - b)).toEqual([1, 2]);
    tickConsent();
    expect(signButton()).toBeDisabled();
    expect(screen.queryByRole("button", { name: "Retry Page 1" })).toBeNull();

    pdfThatRenders();
    fireEvent.click(retry);

    await waitFor(() => expect(screen.queryByRole("button", { name: "Retry Page 2" })).toBeNull());
    await waitFor(() => expect(signButton()).toBeEnabled());
  });

  it("keeps assent disabled while the pages are still rendering", async () => {
    const first = deferred<void>();
    renderPage.mockImplementation((page: number) => (page === 1 ? first.promise : Promise.resolve()));
    loadPdfSet.mockResolvedValue({ pageCount: 2, renderPage, destroy: async () => undefined });

    render(<SigningPage payload={filled()} />);
    await waitFor(() => expect(renderPage).toHaveBeenCalledTimes(2));
    tickConsent();
    expect(signButton()).toBeDisabled();

    await act(async () => {
      first.resolve();
      await first.promise;
    });

    await waitFor(() => expect(signButton()).toBeEnabled());
  });
});

import { loadPdf } from "./pdfjs";

/**
 * The text layer `loadPdf` lays over a page, against a stand-in for PDF.js.
 *
 * jsdom has no PDF engine, so `pdfjs-dist` is replaced by a page that reports viewports the way
 * `PageViewport` does and a `TextLayer` that writes each text item into its container. What is
 * under test is this module's half: the scale it derives, the size it gives the layer, that a
 * re-layout replaces the layer, and that a superseded layout never reaches the screen.
 */

interface FakeViewport {
  width: number;
  height: number;
  scale: number;
  userUnit: number;
  rotation: number;
}

interface FakeTextLayerOptions {
  textContentSource: { items: { str: string }[] };
  container: HTMLElement;
  viewport: FakeViewport;
}

const mockTextLayers: FakeTextLayerOptions[] = [];
const mockGetTextContent = jest.fn();
const mockPage = { rotation: 0, userUnit: 1 };

jest.mock("pdfjs-dist/build/pdf.worker.min.mjs?url", () => "/build/pdf.worker.min.mjs", { virtual: true });
jest.mock("pdfjs-dist", () => {
  class AbortException extends Error {
    override name = "AbortException";
  }

  class TextLayer {
    readonly textContentItemsStr: string[] = [];

    constructor(private readonly options: FakeTextLayerOptions) {
      mockTextLayers.push(options);
      options.container.setAttribute("data-main-rotation", String(options.viewport.rotation));
    }

    render(): Promise<void> {
      for (const item of this.options.textContentSource.items) {
        const span = document.createElement("span");
        span.textContent = item.str;
        this.options.container.append(span);
        this.textContentItemsStr.push(item.str);
      }

      return Promise.resolve();
    }

    cancel(): void {}
  }

  return {
    GlobalWorkerOptions: {},
    AbortException,
    TextLayer,
    getDocument: () => ({
      promise: Promise.resolve({
        numPages: 1,
        getPage: async () => ({
          // A US Letter page: 612 x 792 points before any /Rotate.
          getViewport: ({ scale }: { scale: number }): FakeViewport => {
            const quarterTurn = mockPage.rotation % 180 !== 0;
            const width = (quarterTurn ? 792 : 612) * scale * mockPage.userUnit;
            const height = (quarterTurn ? 612 : 792) * scale * mockPage.userUnit;

            return { width, height, scale, userUnit: mockPage.userUnit, rotation: mockPage.rotation };
          },
          getTextContent: (...args: unknown[]) => mockGetTextContent(...args),
        }),
      }),
      destroy: async () => undefined,
    }),
  };
});

const TEXT = { items: [{ str: "This Mutual Non-Disclosure Agreement" }], styles: {} };

beforeEach(() => {
  mockTextLayers.length = 0;
  mockGetTextContent.mockReset();
  mockGetTextContent.mockResolvedValue(TEXT);
  mockPage.rotation = 0;
  mockPage.userUnit = 1;
});

describe("the text layer over a page", () => {
  it("is laid out at the canvas's CSS size and scale, with the page's text in it", async () => {
    const pdf = await loadPdf("/sign/env_1/session/document");
    const host = document.createElement("div");

    await expect(pdf.renderTextLayer!(1, host, 306, 396)).resolves.toBe(true);

    const layer = host.firstElementChild as HTMLElement;
    expect(host.children).toHaveLength(1);
    expect(layer).toHaveClass("textLayer");
    expect(layer.style.width).toBe("306px");
    expect(layer.style.height).toBe("396px");
    expect(layer.style.getPropertyValue("--total-scale-factor")).toBe("0.5");
    expect(layer).toHaveTextContent("This Mutual Non-Disclosure Agreement");
    expect(mockTextLayers[0]?.viewport.scale).toBe(0.5);
    expect(mockGetTextContent).toHaveBeenCalledWith({ includeMarkedContent: true });
  });

  it("is replaced, not stacked, when the page is laid out again, and reads the text once", async () => {
    const pdf = await loadPdf("/sign/env_1/session/document");
    const host = document.createElement("div");

    await pdf.renderTextLayer!(1, host, 612, 792);
    await pdf.renderTextLayer!(1, host, 306, 396);

    expect(host.children).toHaveLength(1);
    expect((host.firstElementChild as HTMLElement).style.width).toBe("306px");
    expect(host.querySelectorAll("span")).toHaveLength(1);
    expect(mockGetTextContent).toHaveBeenCalledTimes(1);
  });

  it("is turned with a quarter-turned page, its unrotated width being the displayed height", async () => {
    mockPage.rotation = 90;
    const pdf = await loadPdf("/sign/env_1/session/document");
    const host = document.createElement("div");

    // Displayed landscape: 792 x 612 points, drawn at half size.
    await pdf.renderTextLayer!(1, host, 396, 306);

    const layer = host.firstElementChild as HTMLElement;
    expect(layer.style.width).toBe("306px");
    expect(layer.style.height).toBe("396px");
    expect(layer).toHaveAttribute("data-main-rotation", "90");
    expect(mockTextLayers[0]?.viewport.scale).toBe(0.5);
  });

  it("scales by CSS pixels per PDF unit on a page with a UserUnit", async () => {
    mockPage.userUnit = 2;
    const pdf = await loadPdf("/sign/env_1/session/document");
    const host = document.createElement("div");

    // 612 x 792 units of 2 points each: 1224 points wide, drawn at 612 CSS pixels. The
    // viewport's scale is a half, but each unit the text is positioned in is one CSS pixel.
    await pdf.renderTextLayer!(1, host, 612, 792);

    expect(mockTextLayers[0]?.viewport.scale).toBe(0.5);
    expect((host.firstElementChild as HTMLElement).style.getPropertyValue("--total-scale-factor")).toBe("1");
  });

  it("reports a page that has no text", async () => {
    mockGetTextContent.mockResolvedValue({ items: [{ str: " " }], styles: {} });
    const pdf = await loadPdf("/sign/env_1/session/document");

    await expect(pdf.renderTextLayer!(1, document.createElement("div"), 612, 792)).resolves.toBe(false);
  });

  it("never puts a superseded layout on screen", async () => {
    let release!: (value: typeof TEXT) => void;
    mockGetTextContent.mockReturnValue(new Promise((resolve) => (release = resolve)));
    const pdf = await loadPdf("/sign/env_1/session/document");
    const host = document.createElement("div");

    const older = pdf.renderTextLayer!(1, host, 612, 792);
    const newer = pdf.renderTextLayer!(1, host, 306, 396);
    release(TEXT);

    await expect(older).rejects.toMatchObject({ name: "AbortException" });
    await expect(newer).resolves.toBe(true);
    expect(host.children).toHaveLength(1);
    expect((host.firstElementChild as HTMLElement).style.width).toBe("306px");
  });
});

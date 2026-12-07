import type { LoadedPdf } from "./pdfjs";
import { composePdfs, loadPdfSet } from "./pdfSet";

function fake(name: string, pageCount: number, calls: string[]): LoadedPdf {
  return {
    pageCount,
    renderPage: (page) => {
      calls.push(`${name}:${page}`);
      return Promise.resolve();
    },
    destroy: () => {
      calls.push(`${name}:destroyed`);
      return Promise.resolve();
    },
  };
}

const canvas = {} as HTMLCanvasElement;

describe("a document set as one PDF", () => {
  it("numbers pages across the set and renders each from its own document", async () => {
    const calls: string[] = [];
    const set = composePdfs([fake("a", 3, calls), fake("b", 1, calls), fake("c", 2, calls)]);

    expect(set.pageCount).toBe(6);

    for (const page of [1, 3, 4, 5, 6]) {
      await set.renderPage(page, canvas, 100, 100, 1);
    }

    expect(calls).toEqual(["a:1", "a:3", "b:1", "c:1", "c:2"]);
  });

  it("refuses a page outside the set rather than drawing another document's page", async () => {
    const set = composePdfs([fake("a", 1, []), fake("b", 1, [])]);

    await expect(set.renderPage(3, canvas, 1, 1, 1)).rejects.toThrow("not in this document set");
    await expect(set.renderPage(0, canvas, 1, 1, 1)).rejects.toThrow("not in this document set");
  });

  it("lays each page's text from its own document, at that document's page number", async () => {
    const calls: string[] = [];
    const withText = (name: string, pageCount: number): LoadedPdf => ({
      ...fake(name, pageCount, calls),
      renderTextLayer: (page, _container, width, height) => {
        calls.push(`${name}:text:${page}@${width}x${height}`);
        return Promise.resolve(true);
      },
    });
    const set = composePdfs([withText("a", 2), withText("b", 1)]);
    const container = {} as HTMLElement;

    await expect(set.renderTextLayer!(2, container, 300, 400)).resolves.toBe(true);
    await expect(set.renderTextLayer!(3, container, 300, 400)).resolves.toBe(true);
    await expect(set.renderTextLayer!(4, container, 300, 400)).rejects.toThrow("not in this document set");

    expect(calls).toEqual(["a:text:2@300x400", "b:text:1@300x400"]);
  });

  it("reports no text for a member that cannot lay any out, rather than guessing", async () => {
    const set = composePdfs([fake("a", 1, []), fake("b", 1, [])]);

    await expect(set.renderTextLayer!(2, {} as HTMLElement, 1, 1)).resolves.toBe(false);
  });

  it("is the document itself when the set has one", () => {
    const only = fake("a", 2, []);

    expect(composePdfs([only])).toBe(only);
  });

  it("destroys every member, and the ones already loaded when a later one fails", async () => {
    const calls: string[] = [];
    const loaded = fake("a", 1, calls);

    await expect(
      loadPdfSet(["/a", "/b"], (url) => (url === "/a" ? Promise.resolve(loaded) : Promise.reject(new Error("boom")))),
    ).rejects.toThrow("boom");

    expect(calls).toEqual(["a:destroyed"]);
  });
});

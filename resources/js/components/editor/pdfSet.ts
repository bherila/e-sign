import type { LoadedPdf } from "./pdfjs";

/**
 * Several loaded PDFs as one, with pages numbered across the set (issue #163).
 *
 * A document set's fields use absolute pages — the first document's pages are 1..n, the
 * second's start at n+1 (docs/preparation/document-sets.md) — so the editor and the signing page
 * want exactly the interface one document gives them, over all the documents in order. This is
 * that, and nothing more: it maps an absolute page to the document it belongs to and that
 * document's own page number, and destroys every member together.
 */
export function composePdfs(members: LoadedPdf[]): LoadedPdf {
  if (members.length === 0) {
    throw new Error("A document set has at least one document.");
  }

  if (members.length === 1) {
    return members[0]!;
  }

  const firstPages: number[] = [];
  let next = 1;

  for (const member of members) {
    firstPages.push(next);
    next += member.pageCount;
  }

  /** The member holding an absolute page, and that page's number within it. */
  function locate(pageNumber: number): { member: LoadedPdf; local: number } | null {
    for (let index = members.length - 1; index >= 0; index--) {
      if (pageNumber >= firstPages[index]!) {
        const local = pageNumber - firstPages[index]! + 1;

        return local > members[index]!.pageCount ? null : { member: members[index]!, local };
      }
    }

    return null;
  }

  const notInSet = (pageNumber: number): Promise<never> =>
    Promise.reject(new Error(`Page ${pageNumber} is not in this document set.`));

  return {
    pageCount: next - 1,

    renderPage(pageNumber, canvas, cssWidth, cssHeight, devicePixelRatio) {
      const found = locate(pageNumber);

      return found === null
        ? notInSet(pageNumber)
        : found.member.renderPage(found.local, canvas, cssWidth, cssHeight, devicePixelRatio);
    },

    // A member without a text layer reports its pages as carrying no text, which is what the
    // reader is told; it is never mistaken for a page that has some.
    renderTextLayer(pageNumber, container, cssWidth, cssHeight) {
      const found = locate(pageNumber);

      if (found === null) {
        return notInSet(pageNumber);
      }

      return found.member.renderTextLayer === undefined
        ? Promise.resolve(false)
        : found.member.renderTextLayer(found.local, container, cssWidth, cssHeight);
    },

    async destroy() {
      await Promise.all(members.map((member) => member.destroy()));
    },
  };
}

/** Load each URL in order and compose them. One URL is exactly `loadPdf`. */
export async function loadPdfSet(
  urls: string[],
  load: (url: string) => Promise<LoadedPdf>,
): Promise<LoadedPdf> {
  const members: LoadedPdf[] = [];

  try {
    for (const url of urls) {
      members.push(await load(url));
    }
  } catch (error) {
    await Promise.all(members.map((member) => member.destroy()));
    throw error;
  }

  return composePdfs(members);
}

import { RequestError, requestJson } from '@/lib/requestJson';

export interface UploadedDocument {
  id: string;
  title: string;
  status: string;
  page_count: number | null;
}

/**
 * Upload PDFs one at a time through the documents route, which runs the real preflight. A file
 * that is refused stops the batch with the server's own reasons, named by file, so the person
 * knows which file to fix. Already uploaded files are returned with the error, not lost.
 */
export async function uploadDocuments(
  url: string,
  files: File[],
  onProgress?: (done: number, total: number) => void,
): Promise<UploadedDocument[]> {
  const uploaded: UploadedDocument[] = [];

  for (const [index, file] of files.entries()) {
    const form = new FormData();
    form.append('file', file);
    form.append('title', file.name.replace(/\.pdf$/i, '').slice(0, 200) || 'Document');

    try {
      uploaded.push(await requestJson<UploadedDocument>(url, 'POST', form));
    } catch (failure) {
      if (failure instanceof RequestError) {
        const detail = [...Object.values(failure.fieldErrors).flat(), ...findingMessages(failure.details.findings)].join(' ');

        throw new RequestError(`${file.name}: ${detail || failure.message}`, failure.status, failure.code);
      }

      throw failure;
    }

    onProgress?.(index + 1, files.length);
  }

  return uploaded;
}

/** The preflight findings a refused upload carries, as sentences. */
export function findingMessages(findings: unknown): string[] {
  if (!Array.isArray(findings)) return [];

  return findings
    .map((finding: unknown) =>
      finding !== null && typeof finding === 'object' && typeof (finding as { message?: unknown }).message === 'string'
        ? (finding as { message: string }).message
        : '',
    )
    .filter((message) => message !== '');
}

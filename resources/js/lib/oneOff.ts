import { navigate } from '@/lib/navigate';
import { RequestError, requestJson } from '@/lib/requestJson';
import type { UploadedDocument } from '@/lib/uploadDocuments';
import { type Party, starterSchema } from '@/parties/parties';
import { fill, type Template, type TemplateVersionSummary } from '@/templates/model';

export interface OneOffUrls {
  templatesStore: string;
  versions: string;
  editor: string;
  /** Where the editor's "continue" link returns to, with `__TEMPLATE__`. */
  resume: string;
}

/**
 * Documents that are already in the workspace, sent once: a one-off template is created for
 * them, its first version drafted with the chosen parties, and the field editor opened with a
 * "continue" link back to the new-agreement flow. Shared by an uploaded PDF and a rendered draft,
 * which differ only in how the document got here.
 */
export async function startOneOff(urls: OneOffUrls, title: string, documents: UploadedDocument[], parties: Party[]): Promise<void> {
  const [first, ...rest] = documents;
  if (!first) throw new RequestError('No document was prepared.', 0);

  const template = await requestJson<Template>(urls.templatesStore, 'POST', {
    name: title.trim().slice(0, 200),
    description: 'One-off agreement. Retired automatically once the agreement is created; restore it to reuse.',
  });

  const version = await requestJson<TemplateVersionSummary>(fill(urls.versions, { template: template.id }), 'POST', {
    document_id: first.id,
    ...(rest.length > 0 ? { additional_document_ids: rest.map((document) => document.id) } : {}),
    field_schema: starterSchema(first.id, parties),
  });

  const resume = fill(urls.resume, { template: template.id });
  navigate(`${fill(urls.editor, { template: template.id, version: version.version })}?continue=${encodeURIComponent(resume)}`);
}

/** A failed request as one sentence, with every field message once. */
export function failureText(failure: unknown, fallback: string): string {
  if (!(failure instanceof RequestError)) return fallback;

  return [failure.message, ...Object.values(failure.fieldErrors).flat()].filter((line, index, all) => all.indexOf(line) === index).join(' ');
}

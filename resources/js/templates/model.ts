import type { FieldSchemaDocument } from '@/schema/fieldSchema';

/** The shapes of App\Http\Resources\Templates\{TemplateResource, TemplateVersionResource}. */

export interface TemplateVersionSummary {
  id: string;
  version: number;
  status: 'draft' | 'published';
  published_at: string | null;
  document?: { id: string | null; revision_id: string | null; title?: string | null; page_count: number | null };
  recipients?: { id: string; name?: string; role?: string; designation?: string; stage?: number | null }[] | null;
  created_at?: string | null;
  field_schema?: FieldSchemaDocument;
}

export interface Template {
  id: string;
  name: string;
  description: string | null;
  allow_decline: boolean | null;
  show_save_for_later: boolean | null;
  retired_at: string | null;
  current_version: { id: string; version: number; published_at: string | null } | null;
  versions: TemplateVersionSummary[];
  created_at: string | null;
  updated_at: string | null;
}

export interface TemplatePageBase {
  workspace: { publicId: string; name: string };
  permissions: { manage: boolean; send: boolean };
  urls: {
    templates: string;
    store: string;
    documents: string;
    /** With `__TEMPLATE__` (and `__VERSION__`) placeholders. */
    template: string;
    versions: string;
    version: string;
    publish: string;
    editor: string;
    newAgreement: string | null;
  };
}

export function fill(url: string, ids: { template?: string; version?: string | number }): string {
  let out = url;

  if (ids.template !== undefined) out = out.replaceAll('__TEMPLATE__', encodeURIComponent(ids.template));
  if (ids.version !== undefined) out = out.replaceAll('__VERSION__', encodeURIComponent(String(ids.version)));

  return out;
}

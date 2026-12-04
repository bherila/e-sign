import { csrfToken, errorFrom } from '@/lib/requestJson';

export type DraftFormat = 'markdown' | 'latex';

export const FORMAT_LABELS: Record<DraftFormat, string> = { markdown: 'Markdown', latex: 'LaTeX' };

export interface DocumentDraft {
  id: string;
  name: string;
  format: DraftFormat;
  source: string;
  variables: string[];
  created_by: { name: string } | null;
  updated_by: { name: string } | null;
  created_at: string | null;
  updated_at: string | null;
}

/** What to render: a saved draft as it is stored, or a source as it is on screen. */
export type DraftInput = { draft_id: string } | { format: DraftFormat; source: string };

/**
 * The variables a source names, once each, in order of first use. The same grammar as the
 * server's DraftVariables: `{{ name }}`, a lowercase letter then up to 63 lowercase letters,
 * digits or underscores. The server decides; this only lays out the inputs.
 */
export function draftVariables(source: string): string[] {
  const names: string[] = [];

  for (const match of source.matchAll(/\{\{\s*([a-z][a-z0-9_]{0,63})\s*\}\}/g)) {
    const name = match[1];
    if (name !== undefined && !names.includes(name)) names.push(name);
  }

  return names;
}

/** `client_name` → `Client name`, for an input's label. */
export function variableLabel(name: string): string {
  const words = name.replace(/_+/g, ' ').trim();

  return words.charAt(0).toUpperCase() + words.slice(1);
}

/**
 * A variable's value as entered, or ''. An own-property read: a variable may be named
 * `constructor` or `toString`, which a plain lookup would find on Object's prototype.
 */
export function valueOf(values: Record<string, string>, name: string): string {
  return Object.hasOwn(values, name) ? (values[name] ?? '') : '';
}

/** Only the values the source uses, so a stale input from an earlier edit is never sent. */
export function valuesFor(names: string[], values: Record<string, string>): Record<string, string> {
  return Object.fromEntries(names.map((name) => [name, valueOf(values, name)]));
}

/**
 * A preview: the PDF as a Blob. A refusal is the server's JSON, turned into a RequestError the
 * way requestJson turns any other.
 */
export async function previewDraft(url: string, input: DraftInput, values: Record<string, string>): Promise<Blob> {
  const response = await fetch(url, {
    method: 'POST',
    credentials: 'include',
    headers: {
      Accept: 'application/pdf, application/json',
      'Content-Type': 'application/json',
      'X-CSRF-TOKEN': csrfToken(),
      'X-Requested-With': 'XMLHttpRequest',
    },
    body: JSON.stringify({ ...input, values }),
  });

  if (!response.ok) {
    let data: unknown = null;

    try {
      data = await response.json();
    } catch {
      data = null;
    }

    throw errorFrom(response.status, data);
  }

  return response.blob();
}

/** The engine's own error lines, when a render failed in the source. */
export function engineErrors(details: Record<string, unknown>): string[] {
  const errors = details.errors;

  return Array.isArray(errors) ? errors.filter((line): line is string => typeof line === 'string') : [];
}

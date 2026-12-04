import { useEffect, useId, useMemo, useState } from 'react';

import DraftPreview from '@/components/agreements/DraftPreview';
import PartiesEditor from '@/components/parties/PartiesEditor';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import {
  type DocumentDraft,
  type DraftFormat,
  type DraftInput,
  draftVariables,
  engineErrors,
  FORMAT_LABELS,
  previewDraft,
  valueOf,
  valuesFor,
  variableLabel,
} from '@/drafting/model';
import { failureText, type OneOffUrls, startOneOff } from '@/lib/oneOff';
import { RequestError, requestJson } from '@/lib/requestJson';
import { findingMessages, type UploadedDocument } from '@/lib/uploadDocuments';
import { newParty, type Party, partyProblems } from '@/parties/parties';

export interface DraftSourceUrls extends OneOffUrls {
  drafts: string;
  draftsStore: string;
  /** A saved draft, with `__DRAFT__`. */
  draft: string;
  draftsPreview: string;
  draftsRender: string;
}

interface DraftSourceProps {
  urls: DraftSourceUrls;
  /** The formats this deployment renders; the section is not shown when there are none. */
  formats: DraftFormat[];
}

const selectClass =
  'border-input h-9 rounded-md border bg-transparent px-2 text-sm shadow-xs focus-visible:outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:opacity-50 dark:bg-input/30';

const STARTERS: Record<DraftFormat, string> = {
  markdown: '# Services agreement\n\nThis agreement is between **{{ client_name }}** and us, starting {{ start_date }}.\n\n## Fees\n\n{{ client_name }} pays {{ fee }} a month.\n',
  latex:
    '\\documentclass[11pt]{article}\n\\usepackage[margin=1in]{geometry}\n\\begin{document}\n\\section*{Services agreement}\nThis agreement is between \\textbf{ {{ client_name }} } and us, starting {{ start_date }}.\n\n{{ client_name }} pays {{ fee }} a month.\n\\end{document}\n',
};

/**
 * Writing the document instead of uploading it: Markdown or LaTeX with `{{ variable }}`
 * placeholders, rendered to PDF on the server (docs/preparation/drafting.md).
 *
 * A draft can be saved to the workspace and picked again later. The variables it names become
 * inputs; a preview shows the PDF exactly as it would be sent, and nothing is kept. "Render and
 * place fields" makes it a document through the same intake as an upload, then continues exactly
 * as an uploaded PDF does: a one-off template, the field editor, and back here for the people.
 *
 * A saved draft that has not been changed is rendered by its id, so the document's audit names
 * it; one changed and not saved is rendered from the text on screen, and names no draft.
 */
export default function DraftSource({ urls, formats }: DraftSourceProps) {
  const initialFormat = formats[0] ?? 'markdown';
  const [drafts, setDrafts] = useState<DocumentDraft[] | null>(null);
  const [savedId, setSavedId] = useState<string>('');
  const [name, setName] = useState('');
  const [format, setFormat] = useState<DraftFormat>(initialFormat);
  const [source, setSource] = useState(STARTERS[initialFormat]);
  const [values, setValues] = useState<Record<string, string>>({});
  const [title, setTitle] = useState('');
  const [parties, setParties] = useState<Party[]>(() => [{ ...newParty([]), id: 'signer', role: 'Signer' }]);
  const [preview, setPreview] = useState<{ data: Uint8Array; url: string } | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<{ message: string; lines: string[] } | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const ids = { name: useId(), format: useId(), source: useId(), title: useId(), saved: useId() };

  useEffect(() => {
    let cancelled = false;

    requestJson<{ drafts: DocumentDraft[] }>(urls.drafts)
      .then((result) => {
        if (!cancelled) setDrafts(result.drafts.filter((draft) => formats.includes(draft.format)));
      })
      .catch(() => {
        if (!cancelled) setDrafts([]);
      });

    return () => {
      cancelled = true;
    };
  }, [urls.drafts, formats]);

  useEffect(() => () => {
    if (preview) URL.revokeObjectURL(preview.url);
  }, [preview]);

  const saved = drafts?.find((draft) => draft.id === savedId) ?? null;
  const dirty = saved === null || saved.name !== name.trim() || saved.format !== format || saved.source !== source;
  const variables = useMemo(() => draftVariables(source), [source]);
  const input: DraftInput = saved !== null && !dirty ? { draft_id: saved.id } : { format, source };

  function fail(failure: unknown, fallback: string): void {
    setBusy(null);
    setError({
      message: failureText(failure, fallback),
      // The engine's error lines when the source failed; the preflight's reasons when the PDF
      // rendered but intake refused it, as an upload shows them.
      lines: failure instanceof RequestError ? [...engineErrors(failure.details), ...findingMessages(failure.details.findings)] : [],
    });
  }

  function choose(id: string): void {
    setSavedId(id);
    setNotice(null);
    setError(null);
    const draft = drafts?.find((candidate) => candidate.id === id);

    if (draft) {
      setName(draft.name);
      setFormat(draft.format);
      setSource(draft.source);
      if (title.trim() === '') setTitle(draft.name);
    } else {
      setName('');
      setSource(STARTERS[format]);
    }
  }

  async function save(): Promise<void> {
    if (name.trim() === '') {
      setError({ message: 'Give the draft a name to save it.', lines: [] });
      return;
    }

    setError(null);
    setBusy('Saving the draft…');

    try {
      const body = { name: name.trim(), format, source };
      const stored = saved
        ? await requestJson<DocumentDraft>(urls.draft.replaceAll('__DRAFT__', encodeURIComponent(saved.id)), 'PATCH', body)
        : await requestJson<DocumentDraft>(urls.draftsStore, 'POST', body);

      setDrafts((current) => [...(current ?? []).filter((draft) => draft.id !== stored.id), stored].sort((a, b) => a.name.localeCompare(b.name)));
      setSavedId(stored.id);
      setNotice(`Saved “${stored.name}”.`);
      setBusy(null);
    } catch (failure) {
      fail(failure, 'The draft could not be saved.');
    }
  }

  async function showPreview(): Promise<void> {
    setError(null);
    setBusy('Rendering the preview…');

    try {
      const blob = await previewDraft(urls.draftsPreview, input, valuesFor(variables, values));
      setPreview({ data: new Uint8Array(await blob.arrayBuffer()), url: URL.createObjectURL(blob) });
      setBusy(null);
    } catch (failure) {
      fail(failure, 'The preview could not be rendered.');
    }
  }

  async function start(event: React.FormEvent): Promise<void> {
    event.preventDefault();

    const problems = [
      ...(title.trim() === '' ? ['Give the agreement a title.'] : []),
      ...variables.filter((variable) => valueOf(values, variable).trim() === '').map((variable) => `Fill in ${variableLabel(variable)}.`),
      ...partyProblems(parties, { requireContacts: false }),
    ];

    if (problems.length > 0) {
      setError({ message: problems.join(' '), lines: [] });
      return;
    }

    setError(null);

    try {
      setBusy('Rendering the document…');
      const document = await requestJson<UploadedDocument>(urls.draftsRender, 'POST', {
        ...input,
        values: valuesFor(variables, values),
        title: title.trim(),
      });

      setBusy('Preparing the fields…');
      await startOneOff(urls, title, [document], parties);
    } catch (failure) {
      fail(failure, 'The draft could not be rendered.');
    }
  }

  return (
    <form onSubmit={(event) => void start(event)} className='grid gap-5 rounded-lg border p-4 sm:p-6' noValidate aria-labelledby='draft-heading'>
      <div>
        <h2 id='draft-heading' className='text-lg font-semibold'>
          Or write it in {formats.map((candidate) => FORMAT_LABELS[candidate]).join(' or ')}
        </h2>
        <p className='text-muted-foreground mt-1 text-sm'>
          Put <code>{'{{ name }}'}</code> wherever something changes from one agreement to the next, and fill it in below. The document is
          rendered to PDF, then you place the fields as for an upload.
        </p>
      </div>

      <div className='grid gap-3 sm:grid-cols-[1fr_1fr_auto]'>
        <div className='grid gap-1.5'>
          <Label htmlFor={ids.saved}>Start from</Label>
          <select id={ids.saved} className={selectClass} value={savedId} disabled={busy !== null} onChange={(event) => choose(event.target.value)}>
            <option value=''>A new draft</option>
            {(drafts ?? []).map((draft) => (
              <option key={draft.id} value={draft.id}>
                {draft.name}
              </option>
            ))}
          </select>
        </div>
        <div className='grid gap-1.5'>
          <Label htmlFor={ids.name}>Draft name</Label>
          <Input id={ids.name} value={name} maxLength={200} onChange={(event) => setName(event.target.value)} placeholder='Services agreement' />
        </div>
        <div className='grid gap-1.5'>
          <Label htmlFor={ids.format}>Format</Label>
          <select
            id={ids.format}
            className={selectClass}
            value={format}
            disabled={busy !== null}
            onChange={(event) => {
              const next = event.target.value as DraftFormat;
              if (source === STARTERS[format]) setSource(STARTERS[next]);
              setFormat(next);
            }}
          >
            {formats.map((candidate) => (
              <option key={candidate} value={candidate}>
                {FORMAT_LABELS[candidate]}
              </option>
            ))}
          </select>
        </div>
      </div>

      <div className='grid gap-1.5'>
        <Label htmlFor={ids.source}>{FORMAT_LABELS[format]} source</Label>
        <Textarea
          id={ids.source}
          value={source}
          rows={14}
          spellCheck={false}
          className='max-h-[32rem] min-h-48 font-mono text-xs'
          onChange={(event) => setSource(event.target.value)}
        />
        <div className='flex flex-wrap items-center gap-2'>
          <Button type='button' variant='outline' disabled={busy !== null || (!dirty && saved !== null)} onClick={() => void save()}>
            {saved ? 'Save changes' : 'Save as a draft'}
          </Button>
          {notice ? (
            <span className='text-muted-foreground text-sm' aria-live='polite'>
              {notice}
            </span>
          ) : null}
          {saved !== null && dirty ? <span className='text-muted-foreground text-sm'>Changed since it was saved.</span> : null}
        </div>
      </div>

      <div className='grid gap-2'>
        <h3 className='font-medium'>Variables</h3>
        {variables.length === 0 ? (
          <p className='text-muted-foreground text-sm'>The draft has no variables. It is sent exactly as written.</p>
        ) : (
          <div className='grid gap-3 sm:grid-cols-2'>
            {variables.map((variable) => (
              <label key={variable} className='grid gap-1 text-sm'>
                <span>
                  {variableLabel(variable)} <code className='text-muted-foreground text-xs'>{`{{ ${variable} }}`}</code>
                </span>
                <Textarea
                  rows={1}
                  className='min-h-9'
                  value={valueOf(values, variable)}
                  onChange={(event) => setValues((current) => ({ ...current, [variable]: event.target.value }))}
                />
              </label>
            ))}
          </div>
        )}
        <div>
          <Button type='button' variant='outline' disabled={busy !== null} onClick={() => void showPreview()}>
            Preview PDF
          </Button>
        </div>
        {preview ? (
          <div className='grid gap-1'>
            <DraftPreview data={preview.data} />
            <a href={preview.url} download={`${(title.trim() || name.trim() || 'draft').replace(/[\\/:*?"<>|]+/g, '-')} (preview).pdf`} className='text-sm underline underline-offset-4'>
              Download the preview
            </a>
          </div>
        ) : null}
      </div>

      <div className='grid gap-1.5'>
        <Label htmlFor={ids.title}>Agreement title</Label>
        <Input id={ids.title} value={title} maxLength={200} onChange={(event) => setTitle(event.target.value)} placeholder='Services agreement — Acme' />
      </div>

      <div className='grid gap-2'>
        <h3 className='font-medium'>Parties</h3>
        <PartiesEditor parties={parties} onChange={setParties} withContacts={false} disabled={busy !== null} />
      </div>

      {error ? (
        <Alert variant='destructive'>
          <AlertDescription>
            <p>{error.message}</p>
            {error.lines.length > 0 ? <pre className='mt-2 overflow-x-auto text-xs whitespace-pre-wrap'>{error.lines.join('\n')}</pre> : null}
          </AlertDescription>
        </Alert>
      ) : null}

      {busy ? (
        <p className='text-muted-foreground text-sm' aria-live='polite'>
          {busy}
        </p>
      ) : null}

      <div>
        <Button type='submit' disabled={busy !== null}>
          Render and place fields
        </Button>
      </div>
    </form>
  );
}

import { useId, useState } from 'react';

import { formatDate } from '@/agreements/model';
import PartiesEditor from '@/components/parties/PartiesEditor';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { navigate } from '@/lib/navigate';
import { RequestError, requestJson } from '@/lib/requestJson';
import { partiesOf, type Party, partyProblems, withParties } from '@/parties/parties';
import type { FieldSchemaDocument } from '@/schema/fieldSchema';
import { fill, type Template, type TemplatePageBase, type TemplateVersionSummary } from '@/templates/model';

export interface TemplatePage extends TemplatePageBase {
  template: Template;
}

interface TemplateDetailProps {
  page: TemplatePage;
}

interface VersionDetail extends TemplateVersionSummary {
  field_schema: FieldSchemaDocument;
  documents?: { position: number; document_id: string | null; title: string; page_count: number }[];
  /** Field id to contract term role (issue #230); `{}` when none. */
  term_roles?: Record<string, string>;
}

const DESIGNATION_WORDS: Record<string, string> = { signer: 'acts', approver: 'approves', cc: 'gets a copy' };

function messageOf(failure: unknown, fallback: string): string {
  if (!(failure instanceof RequestError)) return fallback;

  const extra = Object.values(failure.fieldErrors).flat();

  return [failure.message, ...extra].filter((line, index, all) => all.indexOf(line) === index).join(' ');
}

type Tristate = 'inherit' | 'yes' | 'no';

function toTristate(value: boolean | null): Tristate {
  return value === null ? 'inherit' : value ? 'yes' : 'no';
}

function fromTristate(value: Tristate): boolean | null {
  return value === 'inherit' ? null : value === 'yes';
}

/**
 * One template: its details, its signer options, and its versions. A draft version is edited
 * (fields in the editor, parties here) and then published; a published version is frozen, and
 * changing it means drafting the next version. Agreements copy the version they are sent from,
 * so nothing here can change an agreement already out.
 */
export default function TemplateDetail({ page }: TemplateDetailProps) {
  const [template, setTemplate] = useState<Template>(page.template);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [editingDetails, setEditingDetails] = useState(false);
  const [name, setName] = useState(page.template.name);
  const [description, setDescription] = useState(page.template.description ?? '');
  const [partiesFor, setPartiesFor] = useState<{ version: VersionDetail; parties: Party[] } | null>(null);
  const nameId = useId();
  const descriptionId = useId();
  const declineId = useId();
  const laterId = useId();

  const manage = page.permissions.manage;
  const templateUrl = fill(page.urls.template, { template: template.id });
  const versions = [...template.versions].sort((a, b) => b.version - a.version);
  const hasDraft = versions.some((version) => version.status === 'draft');

  async function run<T>(label: string, action: () => Promise<T>, done?: string): Promise<T | null> {
    setBusy(label);
    setError(null);
    setNotice(null);

    try {
      const result = await action();
      if (done) setNotice(done);
      return result;
    } catch (failure) {
      setError(messageOf(failure, 'The change could not be made.'));
      return null;
    } finally {
      setBusy(null);
    }
  }

  async function patchTemplate(body: Record<string, unknown>, done: string): Promise<void> {
    const updated = await run('Saving…', () => requestJson<Template>(templateUrl, 'PATCH', body), done);
    if (updated) setTemplate(updated);
  }

  async function reload(): Promise<void> {
    setTemplate(await requestJson<Template>(templateUrl));
  }

  async function publish(version: TemplateVersionSummary): Promise<void> {
    const ok = await run(
      'Publishing…',
      () => requestJson(fill(page.urls.publish, { template: template.id, version: version.version }), 'POST', {}),
      `Version ${version.version} is published. New agreements use it from now on.`,
    );
    if (ok !== null) await reload();
  }

  async function loadVersion(version: number): Promise<VersionDetail | null> {
    return run('Loading…', () => requestJson<VersionDetail>(fill(page.urls.version, { template: template.id, version })));
  }

  async function startPartiesEdit(version: TemplateVersionSummary): Promise<void> {
    const detail = await loadVersion(version.version);
    if (detail) setPartiesFor({ version: detail, parties: partiesOf(detail.field_schema) });
  }

  async function saveParties(): Promise<void> {
    if (!partiesFor) return;

    const problems = partyProblems(partiesFor.parties, { requireContacts: false });
    if (problems.length > 0) {
      setError(problems.join(' '));
      return;
    }

    const ok = await run(
      'Saving the parties…',
      () =>
        requestJson(fill(page.urls.version, { template: template.id, version: partiesFor.version.version }), 'PATCH', {
          field_schema: withParties(partiesFor.version.field_schema, partiesFor.parties),
        }),
      'Parties saved.',
    );

    if (ok !== null) {
      setPartiesFor(null);
      await reload();
    }
  }

  async function draftNextVersion(): Promise<void> {
    const latest = versions[0];
    if (!latest) return;

    const detail = await loadVersion(latest.version);
    if (!detail) return;

    const ids = (detail.documents ?? []).map((document) => document.document_id).filter((id): id is string => id !== null);
    const [first, ...rest] = ids.length > 0 ? ids : [detail.document?.id ?? ''];

    const created = await run('Drafting the next version…', () =>
      requestJson<TemplateVersionSummary>(fill(page.urls.versions, { template: template.id }), 'POST', {
        document_id: first,
        ...(rest.length > 0 ? { additional_document_ids: rest } : {}),
        field_schema: detail.field_schema,
        // The next version starts with the roles this one has, like its fields.
        term_roles: detail.term_roles ?? {},
      }),
    );

    if (created) navigate(fill(page.urls.editor, { template: template.id, version: created.version }));
  }

  return (
    <div className='grid gap-8'>
      <div className='grid gap-3'>
        <p className='text-sm'>
          <a href={page.urls.templates} className='underline underline-offset-4'>
            Templates
          </a>
        </p>
        {editingDetails ? (
          <form
            className='grid max-w-2xl gap-4'
            onSubmit={(event) => {
              event.preventDefault();
              void patchTemplate({ name: name.trim(), description: description.trim() === '' ? null : description.trim() }, 'Saved.').then(
                () => setEditingDetails(false),
              );
            }}
          >
            <div className='grid gap-1.5'>
              <Label htmlFor={nameId}>Name</Label>
              <Input id={nameId} value={name} maxLength={200} onChange={(event) => setName(event.target.value)} />
            </div>
            <div className='grid gap-1.5'>
              <Label htmlFor={descriptionId}>Description</Label>
              <Textarea id={descriptionId} value={description} maxLength={2000} rows={2} onChange={(event) => setDescription(event.target.value)} />
            </div>
            <div className='flex gap-2'>
              <Button type='submit' disabled={busy !== null || name.trim() === ''}>
                Save
              </Button>
              <Button type='button' variant='ghost' onClick={() => setEditingDetails(false)}>
                Cancel
              </Button>
            </div>
          </form>
        ) : (
          <div className='flex flex-wrap items-start justify-between gap-4'>
            <div className='min-w-0'>
              <h1 className='text-2xl font-semibold tracking-tight break-words'>{template.name}</h1>
              {template.description ? <p className='text-muted-foreground mt-1'>{template.description}</p> : null}
              {template.retired_at ? (
                <p className='mt-2 text-sm'>Retired {formatDate(template.retired_at)}: not offered for new agreements.</p>
              ) : null}
            </div>
            <div className='flex flex-wrap gap-2'>
              {page.urls.newAgreement && page.permissions.send && template.current_version && !template.retired_at ? (
                <Button asChild>
                  <a href={fill(page.urls.newAgreement, { template: template.id })}>Use template</a>
                </Button>
              ) : null}
              {manage ? (
                <>
                  <Button type='button' variant='outline' onClick={() => setEditingDetails(true)}>
                    Rename
                  </Button>
                  <Button
                    type='button'
                    variant='outline'
                    disabled={busy !== null}
                    onClick={() =>
                      void patchTemplate(
                        { retired: template.retired_at === null },
                        template.retired_at === null ? 'Retired. Agreements already sent are not affected.' : 'Restored.',
                      )
                    }
                  >
                    {template.retired_at === null ? 'Retire' : 'Restore'}
                  </Button>
                </>
              ) : null}
            </div>
          </div>
        )}
      </div>

      {notice ? (
        <p role='status' className='rounded-md border px-4 py-3 text-sm'>
          {notice}
        </p>
      ) : null}
      {error ? (
        <Alert variant='destructive'>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      ) : null}
      {busy ? (
        <p className='text-muted-foreground text-sm' aria-live='polite'>
          {busy}
        </p>
      ) : null}

      <section aria-labelledby='versions-heading' className='grid gap-3'>
        <div className='flex flex-wrap items-center justify-between gap-2'>
          <h2 id='versions-heading' className='text-lg font-semibold'>
            Versions
          </h2>
          {manage && !hasDraft && versions.length > 0 ? (
            <Button type='button' variant='outline' size='sm' disabled={busy !== null} onClick={() => void draftNextVersion()}>
              Draft a new version
            </Button>
          ) : null}
        </div>
        <ul className='divide-y rounded-lg border'>
          {versions.map((version) => {
            const parties = version.recipients ?? [];
            const isCurrent = template.current_version?.id === version.id;

            return (
              <li key={version.id} className='grid gap-2 px-4 py-3'>
                <div className='flex flex-wrap items-center justify-between gap-2'>
                  <p className='font-medium'>
                    Version {version.version}{' '}
                    <span className='text-muted-foreground font-normal'>
                      {version.status === 'draft'
                        ? '· draft'
                        : `· published ${formatDate(version.published_at)}${isCurrent ? ' · current' : ''}`}
                    </span>
                  </p>
                  <div className='flex flex-wrap gap-2'>
                    <Button asChild variant='outline' size='sm'>
                      <a href={fill(page.urls.editor, { template: template.id, version: version.version })}>
                        {version.status === 'draft' && manage ? 'Place fields' : 'View fields'}
                      </a>
                    </Button>
                    {version.status === 'draft' && manage ? (
                      <>
                        <Button type='button' variant='outline' size='sm' disabled={busy !== null} onClick={() => void startPartiesEdit(version)}>
                          Edit parties
                        </Button>
                        <Button type='button' size='sm' disabled={busy !== null} onClick={() => void publish(version)}>
                          Publish
                        </Button>
                      </>
                    ) : null}
                  </div>
                </div>
                {parties.length > 0 ? (
                  <p className='text-muted-foreground text-sm'>
                    {parties
                      .map((party) => {
                        const label = party.role ?? party.name ?? party.id;
                        // The denormalised list carries the stage and not the designation: no stage means a copy.
                        const designation = party.designation ?? (party.stage ? 'signer' : 'cc');
                        const step = designation !== 'cc' && party.stage ? `, step ${party.stage}` : '';
                        return `${label} ${DESIGNATION_WORDS[designation] ?? designation}${step}`;
                      })
                      .join(' · ')}
                  </p>
                ) : null}
                {partiesFor?.version.id === version.id ? (
                  <div className='grid gap-3 rounded-lg border p-3'>
                    <PartiesEditor
                      parties={partiesFor.parties}
                      onChange={(next) => setPartiesFor({ ...partiesFor, parties: next })}
                      withContacts={false}
                      disabled={busy !== null}
                    />
                    <p className='text-muted-foreground text-xs'>
                      A party who owns fields cannot be removed until their fields are moved or deleted in the editor.
                    </p>
                    <div className='flex gap-2'>
                      <Button type='button' size='sm' disabled={busy !== null} onClick={() => void saveParties()}>
                        Save parties
                      </Button>
                      <Button type='button' size='sm' variant='ghost' onClick={() => setPartiesFor(null)}>
                        Cancel
                      </Button>
                    </div>
                  </div>
                ) : null}
              </li>
            );
          })}
        </ul>
        <p className='text-muted-foreground text-xs'>
          Publishing freezes a version. Agreements copy the version they were sent from, so editing a template never changes an
          agreement already out.
        </p>
      </section>

      {manage ? (
        <section aria-labelledby='options-heading' className='grid max-w-xl gap-3'>
          <h2 id='options-heading' className='text-lg font-semibold'>
            Signer options
          </h2>
          <div className='grid gap-3 sm:grid-cols-2'>
            <label htmlFor={declineId} className='grid gap-1 text-sm'>
              <span className='text-muted-foreground'>Decline button</span>
              <select
                id={declineId}
                className='border-input h-9 rounded-md border bg-transparent px-2 text-sm dark:bg-input/30'
                value={toTristate(template.allow_decline)}
                disabled={busy !== null}
                onChange={(event) => void patchTemplate({ allow_decline: fromTristate(event.target.value as Tristate) }, 'Saved.')}
              >
                <option value='inherit'>Workspace default</option>
                <option value='yes'>Offered</option>
                <option value='no'>Not offered</option>
              </select>
            </label>
            <label htmlFor={laterId} className='grid gap-1 text-sm'>
              <span className='text-muted-foreground'>Finish later</span>
              <select
                id={laterId}
                className='border-input h-9 rounded-md border bg-transparent px-2 text-sm dark:bg-input/30'
                value={toTristate(template.show_save_for_later)}
                disabled={busy !== null}
                onChange={(event) => void patchTemplate({ show_save_for_later: fromTristate(event.target.value as Tristate) }, 'Saved.')}
              >
                <option value='inherit'>Workspace default</option>
                <option value='yes'>Offered</option>
                <option value='no'>Not offered</option>
              </select>
            </label>
          </div>
          <p className='text-muted-foreground text-xs'>Copied onto each agreement when it is created from this template.</p>
        </section>
      ) : null}
    </div>
  );
}

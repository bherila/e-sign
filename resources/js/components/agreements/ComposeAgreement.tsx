import { useEffect, useId, useMemo, useState } from 'react';

import {
  clearedSenderValues,
  missingSenderValues,
  senderFields,
  type SenderValue,
  templateRecipientsPayload,
  type Tristate,
  tristateValue,
  valuesPayload,
} from '@/agreements/compose';
import { displayName, type Recipient as EnvelopeRecipient } from '@/agreements/model';
import DraftSource from '@/components/agreements/DraftSource';
import UploadSource from '@/components/agreements/UploadSource';
import PartiesEditor from '@/components/parties/PartiesEditor';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { DraftFormat } from '@/drafting/model';
import { navigate } from '@/lib/navigate';
import { RequestError, requestJson } from '@/lib/requestJson';
import { partiesOf, type Party, partyProblems } from '@/parties/parties';
import { type FieldDefinition, type FieldSchemaDocument,fieldTypeLabel } from '@/schema/fieldSchema';
import { fill, type Template, type TemplateVersionSummary } from '@/templates/model';

export interface ComposePage {
  mode: 'create' | 'edit';
  workspace: { publicId: string; name: string };
  defaults: { expiresInHours: number; requireOtp: boolean | null; allowDecline: boolean | null; showSaveForLater: boolean | null };
  urls: {
    list: string;
    store: string;
    templates: string;
    template: string;
    version: string;
    documents: string;
    templatesStore: string;
    versions: string;
    publish: string;
    editor: string;
    resume: string;
    drafts: string;
    draftsStore: string;
    draft: string;
    draftsPreview: string;
    draftsRender: string;
  };
  /** Markdown and LaTeX drafting, where this deployment renders it. */
  drafting?: { formats: DraftFormat[] };
  preselectTemplate?: string | null;
  /** A one-off template the upload flow just prepared: published here, retired once sent. */
  oneOffTemplate?: string | null;
  /**
   * The contract this agreement is being prepared against (`?contract=` from a contract's page):
   * once signed it is attached there as the kind chosen, instead of starting a new contract.
   */
  contract?: ContractToSendAgainst | null;
  draft?: {
    envelope: {
      id: string;
      title: string;
      signing_mode: 'sequential' | 'parallel';
      recipients: EnvelopeRecipient[];
      expires_in_hours: number | null;
    };
    fieldSchema: FieldSchemaDocument;
    values: Record<string, SenderValue>;
    updateUrl: string;
    detailUrl: string;
  };
}

export interface ContractToSendAgainst {
  id: string;
  title: string;
  reference: string | null;
  kinds: { value: string; label: string }[];
}

/** What the agreement will be in the contract's history, as `contract` on the request. */
export interface ContractLinkChoice {
  attach: boolean;
  kind: string;
  restates: boolean;
  effectiveDate: string;
}

/** The `contract` object to send, or null when the agreement is to start a contract of its own. */
export function contractPayload(contract: ContractToSendAgainst | null | undefined, choice: ContractLinkChoice): Record<string, unknown> | null {
  if (!contract || !choice.attach) return null;

  return {
    id: contract.id,
    kind: choice.kind,
    restates: choice.kind === 'amendment' && choice.restates,
    ...(choice.effectiveDate === '' ? {} : { effective_date: choice.effectiveDate }),
  };
}

function kindLabelOf(contract: ContractToSendAgainst, kind: string): string {
  return contract.kinds.find((option) => option.value === kind)?.label ?? kind;
}

interface ComposeAgreementProps {
  page: ComposePage;
}

interface VersionDetail extends TemplateVersionSummary {
  field_schema: FieldSchemaDocument;
}

type Source = { kind: 'template'; template: Template; version: VersionDetail; oneOff: boolean };

type Step = 'source' | 'recipients' | 'details' | 'review';

const STEPS: { key: Step; label: string }[] = [
  { key: 'source', label: 'Document' },
  { key: 'recipients', label: 'Recipients' },
  { key: 'details', label: 'Details' },
  { key: 'review', label: 'Review and send' },
];

interface Problem {
  code?: string;
  message: string;
}

const selectClass = 'border-input h-9 rounded-md border bg-transparent px-2 text-sm shadow-xs dark:bg-input/30';

function TristateSelect({
  id,
  value,
  onChange,
  inheritLabel,
  yes,
  no,
}: {
  id: string;
  value: Tristate;
  onChange: (value: Tristate) => void;
  inheritLabel: string;
  yes: string;
  no: string;
}) {
  return (
    <select id={id} className={selectClass} value={value} onChange={(event) => onChange(event.target.value as Tristate)}>
      <option value='inherit'>{inheritLabel}</option>
      <option value='yes'>{yes}</option>
      <option value='no'>{no}</option>
    </select>
  );
}

function SenderFieldInput({
  field,
  value,
  onChange,
}: {
  field: FieldDefinition;
  value: SenderValue | undefined;
  onChange: (value: SenderValue) => void;
}) {
  const id = useId();
  const label = field.label ?? field.alias ?? field.id;

  if (field.type === 'checkbox') {
    return (
      <label htmlFor={id} className='flex items-center gap-2 text-sm'>
        <input id={id} type='checkbox' className='h-4 w-4' checked={value === true} onChange={(event) => onChange(event.target.checked)} />
        {label}
        {field.required !== false ? <span className='text-muted-foreground'>(required)</span> : null}
      </label>
    );
  }

  return (
    <div className='grid gap-1.5'>
      <Label htmlFor={id}>
        {label} <span className='text-muted-foreground font-normal'>· {fieldTypeLabel(field.type)}{field.required !== false ? ', required' : ''}</span>
      </Label>
      <Input
        id={id}
        type={field.type === 'agreement_date' ? 'date' : 'text'}
        value={typeof value === 'string' ? value : ''}
        maxLength={1000}
        onChange={(event) => onChange(event.target.value)}
      />
    </div>
  );
}

function partiesFromDraft(draft: NonNullable<ComposePage['draft']>): Party[] {
  const parties = partiesOf(draft.fieldSchema);
  const byId = new Map(draft.envelope.recipients.map((recipient) => [recipient.schema_recipient_id, recipient]));

  return parties.map((party) => {
    const row = byId.get(party.id);
    return row ? { ...party, name: row.name ?? '', email: row.email ?? '' } : party;
  });
}

/**
 * Preparing an agreement: choose a template (or upload documents and place fields), say who it
 * is with, fill in what the sender fills in, choose the settings, then save it as a draft or
 * send it. Every check here is repeated by the server, which is the one that decides; a refused
 * send keeps the draft and lists every problem at once.
 *
 * Editing a draft corrects the recipients' names and addresses and the sender's values — what
 * the service lets a draft change. The parties, documents and settings belong to what was
 * created; changing them means starting a new agreement.
 */
export default function ComposeAgreement({ page }: ComposeAgreementProps) {
  const editing = page.mode === 'edit' && page.draft !== undefined;
  const [step, setStep] = useState<Step>(editing ? 'recipients' : 'source');
  const [templates, setTemplates] = useState<Template[] | null>(null);
  const [source, setSource] = useState<Source | null>(null);
  const [parties, setParties] = useState<Party[]>(() => (editing && page.draft ? partiesFromDraft(page.draft) : []));
  const [templatePartyIds, setTemplatePartyIds] = useState<Set<string>>(
    () => new Set(editing && page.draft ? page.draft.envelope.recipients.map((recipient) => recipient.schema_recipient_id) : []),
  );
  const [values, setValues] = useState<Record<string, SenderValue>>(() => (editing && page.draft ? { ...page.draft.values } : {}));
  const [title, setTitle] = useState(editing && page.draft ? page.draft.envelope.title : '');
  const [neverExpires, setNeverExpires] = useState(false);
  const [expiryDays, setExpiryDays] = useState(Math.max(1, Math.round(page.defaults.expiresInHours / 24)));
  const [requireOtp, setRequireOtp] = useState<Tristate>('inherit');
  const [allowDecline, setAllowDecline] = useState<Tristate>('inherit');
  const [saveForLater, setSaveForLater] = useState<Tristate>('inherit');
  const againstContract = !editing ? (page.contract ?? null) : null;
  const [link, setLink] = useState<ContractLinkChoice>(() => ({
    attach: againstContract !== null,
    kind: againstContract?.kinds[0]?.value ?? 'amendment',
    restates: false,
    effectiveDate: '',
  }));
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [problems, setProblems] = useState<Problem[]>([]);
  const [draftUrl, setDraftUrl] = useState<string | null>(null);
  // Set once a create-and-send was refused: the draft exists, so another submit from this page
  // would create a second one. The sender continues in that draft's own edit page instead.
  const [savedDraftEditUrl, setSavedDraftEditUrl] = useState<string | null>(null);
  const titleId = useId();
  const expiryId = useId();
  const otpId = useId();
  const declineId = useId();
  const laterId = useId();
  const linkKindId = useId();
  const linkDateId = useId();

  const schema: FieldSchemaDocument | null = editing ? (page.draft?.fieldSchema ?? null) : (source?.version.field_schema ?? null);
  const signingMode = editing && page.draft ? page.draft.envelope.signing_mode : 'sequential';
  const fields = useMemo(() => (schema ? senderFields(schema, signingMode) : []), [schema, signingMode]);

  useEffect(() => {
    if (editing) return;

    let cancelled = false;

    requestJson<{ templates: Template[] }>(`${page.urls.templates}?retired=0`)
      .then((result) => {
        if (cancelled) return;
        const usable = result.templates.filter((template) => template.current_version !== null && template.retired_at === null);
        setTemplates(usable);

        const preselected = usable.find((template) => template.id === page.preselectTemplate);
        if (preselected) void chooseTemplate(preselected);
        if (page.oneOffTemplate) void resumeOneOff(page.oneOffTemplate);
      })
      .catch((failure: unknown) => {
        if (!cancelled) setError(failure instanceof RequestError ? failure.message : 'The templates could not be loaded.');
      });

    return () => {
      cancelled = true;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- load once
  }, []);

  /**
   * Back from the editor with a one-off template: publish its draft (which places any anchored
   * fields and freezes the version this agreement copies), then continue with it.
   */
  async function resumeOneOff(templateId: string): Promise<void> {
    setBusy('Preparing the uploaded document…');
    setError(null);

    try {
      let template = await requestJson<Template>(fill(page.urls.template, { template: templateId }));

      if (!template.current_version) {
        const draft = [...template.versions].filter((version) => version.status === 'draft').sort((a, b) => b.version - a.version)[0];
        if (!draft) throw new RequestError('This upload has no fields to send yet.', 0);

        await requestJson(fill(page.urls.publish, { template: templateId, version: draft.version }), 'POST', {});
        template = await requestJson<Template>(fill(page.urls.template, { template: templateId }));
      }

      await chooseTemplate(template, true);
    } catch (failure) {
      setBusy(null);
      setError(
        failure instanceof RequestError
          ? `${failure.message} ${Object.values(failure.fieldErrors).flat().join(' ')}`.trim()
          : 'The uploaded document could not be prepared.',
      );
    }
  }

  async function chooseTemplate(template: Template, oneOff = false): Promise<void> {
    if (!template.current_version) return;

    setBusy('Loading the template…');
    setError(null);

    try {
      const version = await requestJson<VersionDetail>(
        fill(page.urls.version, { template: template.id, version: template.current_version.version }),
      );
      const templateParties = partiesOf(version.field_schema);

      setSource({ kind: 'template', template, version, oneOff });
      setParties(templateParties);
      setTemplatePartyIds(new Set(templateParties.map((party) => party.id)));
      setValues({});
      setTitle((current) => (current.trim() === '' ? template.name : current));
      setAllowDecline('inherit');
      setSaveForLater('inherit');
      setStep('recipients');
    } catch (failure) {
      setError(failure instanceof RequestError ? failure.message : 'The template could not be loaded.');
    } finally {
      setBusy(null);
    }
  }

  const recipientProblems = partyProblems(parties, { requireContacts: true });
  const missing = missingSenderValues(fields, values);
  const cleared = editing && page.draft ? clearedSenderValues(fields, page.draft.values, values) : [];
  const detailProblems = [
    ...(title.trim() === '' ? ['Give the agreement a title.'] : []),
    ...(!neverExpires && (!Number.isInteger(expiryDays) || expiryDays < 1 || expiryDays > 365)
      ? ['Choose a closing time between 1 and 365 days.']
      : []),
  ];

  function go(next: Step): void {
    setError(null);
    setProblems([]);
    setStep(next);
    window.scrollTo({ top: 0 });
  }

  function requestBody(send: boolean): Record<string, unknown> {
    const body: Record<string, unknown> = {
      title: title.trim(),
      expires_in_hours: neverExpires ? null : expiryDays * 24,
      values: valuesPayload(fields, values),
      send,
    };

    if (requireOtp !== 'inherit') body.require_otp = tristateValue(requireOtp);
    // Omitted means "copy the template's choice"; sent (null included) replaces it.
    if (allowDecline !== 'inherit') body.allow_decline = tristateValue(allowDecline);
    if (saveForLater !== 'inherit') body.show_save_for_later = tristateValue(saveForLater);

    if (source) {
      Object.assign(body, { template_version_id: source.version.id }, templateRecipientsPayload(parties, templatePartyIds));
      if (source.oneOff) body.one_off = true;
    }

    const contract = contractPayload(againstContract, link);
    if (contract) body.contract = contract;

    return body;
  }

  async function submit(send: boolean): Promise<void> {
    setBusy(send ? 'Sending…' : 'Saving the draft…');
    setError(null);
    setProblems([]);
    setDraftUrl(null);

    try {
      const result = editing && page.draft
        ? await requestJson<{ url: string }>(page.draft.updateUrl, 'PATCH', {
            recipients: parties
              .filter((party) => templatePartyIds.has(party.id))
              .map((party) => ({ id: party.id, name: party.name.trim(), email: party.email.trim() })),
            values: valuesPayload(fields, values),
            send,
          })
        : await requestJson<{ url: string }>(page.urls.store, 'POST', requestBody(send));

      navigate(result.url);
    } catch (failure) {
      setBusy(null);

      if (failure instanceof RequestError) {
        const listed = Array.isArray(failure.details.problems) ? (failure.details.problems as Problem[]) : [];
        setProblems([...listed, ...Object.values(failure.fieldErrors).flat().map((message) => ({ message }))]);
        setError(failure.message);
        setDraftUrl(typeof failure.details.draft_url === 'string' ? failure.details.draft_url : null);
        if (!editing && typeof failure.details.edit_url === 'string') setSavedDraftEditUrl(failure.details.edit_url);
      } else {
        setError('The agreement could not be saved.');
      }
    }
  }

  const stepIndex = STEPS.findIndex((candidate) => candidate.key === step);
  const visibleSteps = editing ? STEPS.filter((candidate) => candidate.key !== 'source') : STEPS;

  return (
    <div className='grid gap-6'>
      <div className='grid gap-2'>
        <p className='text-sm'>
          <a href={editing && page.draft ? page.draft.detailUrl : page.urls.list} className='underline underline-offset-4'>
            {editing ? 'Back to the draft' : 'Agreements'}
          </a>
        </p>
        <h1 className='text-2xl font-semibold tracking-tight'>{editing ? 'Edit draft' : 'New agreement'}</h1>
        {againstContract ? (
          <p className='text-muted-foreground text-sm'>
            For the contract “{againstContract.title}”{againstContract.reference ? ` (ref. ${againstContract.reference})` : ''}.
          </p>
        ) : null}
        <ol className='flex flex-wrap gap-x-4 gap-y-1 text-sm' aria-label='Steps'>
          {visibleSteps.map((candidate) => {
            const index = STEPS.findIndex((s) => s.key === candidate.key);
            const current = candidate.key === step;

            return (
              <li key={candidate.key} aria-current={current ? 'step' : undefined} className={current ? 'font-semibold' : 'text-muted-foreground'}>
                {visibleSteps.indexOf(candidate) + 1}. {candidate.label}
                {index < stepIndex ? ' ✓' : ''}
              </li>
            );
          })}
        </ol>
      </div>

      {error ? (
        <Alert variant='destructive'>
          <AlertTitle>{error}</AlertTitle>
          {problems.length > 0 || draftUrl ? (
            <AlertDescription>
              {problems.length > 0 ? (
                <ul className='list-disc pl-5'>
                  {problems.map((problem, index) => (
                    <li key={`${problem.code ?? 'p'}-${index}`}>{problem.message}</li>
                  ))}
                </ul>
              ) : null}
              {savedDraftEditUrl ? (
                <p className='mt-2'>
                  The agreement was saved as a draft.{' '}
                  <a href={savedDraftEditUrl} className='underline underline-offset-4'>
                    Fix it in the saved draft
                  </a>{' '}
                  to send it.
                </p>
              ) : draftUrl ? (
                <p className='mt-2'>
                  <a href={draftUrl} className='underline underline-offset-4'>
                    Open the saved draft
                  </a>
                </p>
              ) : null}
            </AlertDescription>
          ) : null}
        </Alert>
      ) : null}

      {busy ? (
        <p className='text-muted-foreground text-sm' aria-live='polite'>
          {busy}
        </p>
      ) : null}

      {step === 'source' && !editing ? (
        <section aria-labelledby='source-heading' className='grid gap-6'>
          <div className='grid gap-3'>
            <h2 id='source-heading' className='text-lg font-semibold'>
              Start from a template
            </h2>
            {templates === null ? (
              <p className='text-muted-foreground text-sm'>Loading templates…</p>
            ) : templates.length === 0 ? (
              <p className='text-muted-foreground text-sm'>
                No published templates yet. Upload a PDF below, or publish a template first.
              </p>
            ) : (
              <ul className='divide-y rounded-lg border'>
                {templates.map((template) => (
                  <li key={template.id}>
                    <button
                      type='button'
                      disabled={busy !== null}
                      onClick={() => void chooseTemplate(template)}
                      className='flex w-full flex-wrap items-center justify-between gap-2 px-4 py-3 text-left hover:bg-gray-50 dark:hover:bg-gray-800'
                    >
                      <span>
                        <span className='font-medium'>{template.name}</span>
                        {template.description ? <span className='text-muted-foreground block text-sm'>{template.description}</span> : null}
                      </span>
                      <span className='text-muted-foreground text-sm'>Version {template.current_version?.version}</span>
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </div>
          <UploadSource
            urls={{
              templatesStore: page.urls.templatesStore,
              documents: page.urls.documents,
              versions: page.urls.versions,
              editor: page.urls.editor,
              resume: page.urls.resume,
            }}
          />
          {page.drafting && page.drafting.formats.length > 0 ? <DraftSource urls={page.urls} formats={page.drafting.formats} /> : null}
        </section>
      ) : null}

      {step === 'recipients' ? (
        <section aria-labelledby='recipients-heading' className='grid gap-4'>
          <h2 id='recipients-heading' className='text-lg font-semibold'>
            Who is this agreement with?
          </h2>
          <p className='text-muted-foreground text-sm'>
            {editing
              ? 'Correct names and addresses here. The parties themselves are fixed once a draft is created.'
              : source?.oneOff
                ? 'Fill in who each party is. You can add people to copy.'
                : `The roles and order come from “${source?.template.name ?? ''}”. Fill in who each one is; you can add people to copy.`}
          </p>
          <PartiesEditor
            parties={parties}
            onChange={setParties}
            withContacts
            lockedIds={templatePartyIds}
            allowAddActing={false}
            allowAddCopies={!editing}
            disabled={busy !== null || savedDraftEditUrl !== null}
          />
          {recipientProblems.length > 0 ? (
            <ul className='text-muted-foreground list-disc pl-5 text-sm'>
              {recipientProblems.map((problem) => (
                <li key={problem}>{problem}</li>
              ))}
            </ul>
          ) : null}
          <div className='flex flex-wrap gap-2'>
            {!editing ? (
              <Button type='button' variant='outline' onClick={() => go('source')}>
                Back
              </Button>
            ) : null}
            <Button type='button' disabled={recipientProblems.length > 0} onClick={() => go('details')}>
              Continue
            </Button>
          </div>
        </section>
      ) : null}

      {step === 'details' ? (
        <section aria-labelledby='details-heading' className='grid max-w-2xl gap-6'>
          <h2 id='details-heading' className='text-lg font-semibold'>
            Details
          </h2>

          {!editing ? (
            <div className='grid gap-1.5'>
              <Label htmlFor={titleId}>Title</Label>
              <Input id={titleId} value={title} maxLength={255} onChange={(event) => setTitle(event.target.value)} />
              <p className='text-muted-foreground text-xs'>Recipients see this in the invitation and on the signing page.</p>
            </div>
          ) : null}

          {fields.length > 0 ? (
            <fieldset className='grid gap-4'>
              <legend className='mb-2 font-medium'>Filled in by you</legend>
              <p className='text-muted-foreground -mt-2 text-sm'>
                These fields are part of the agreement text recipients review. Nobody else can change them.
              </p>
              {fields.map((field) => (
                <SenderFieldInput
                  key={field.id}
                  field={field}
                  value={values[field.id]}
                  onChange={(value) => setValues((current) => ({ ...current, [field.id]: value }))}
                />
              ))}
            </fieldset>
          ) : null}

          {againstContract ? (
            <fieldset className='grid gap-4'>
              <legend className='mb-2 font-medium'>Contract</legend>
              <label className='flex items-center gap-2 text-sm'>
                <input
                  type='checkbox'
                  className='h-4 w-4'
                  checked={link.attach}
                  onChange={(event) => setLink((current) => ({ ...current, attach: event.target.checked }))}
                />
                When signed, add it to “{againstContract.title}”
              </label>
              {link.attach ? (
                <div className='grid gap-4 sm:grid-cols-2'>
                  <div className='grid gap-1.5'>
                    <Label htmlFor={linkKindId}>As</Label>
                    <select
                      id={linkKindId}
                      className={selectClass}
                      value={link.kind}
                      onChange={(event) => setLink((current) => ({ ...current, kind: event.target.value }))}
                    >
                      {againstContract.kinds.map((option) => (
                        <option key={option.value} value={option.value}>
                          {option.label}
                        </option>
                      ))}
                    </select>
                    {link.kind === 'amendment' ? (
                      <label className='flex items-center gap-2 text-sm'>
                        <input
                          type='checkbox'
                          className='h-4 w-4'
                          checked={link.restates}
                          onChange={(event) => setLink((current) => ({ ...current, restates: event.target.checked }))}
                        />
                        Restates the whole agreement
                      </label>
                    ) : null}
                  </div>
                  <div className='grid gap-1.5'>
                    <Label htmlFor={linkDateId}>Takes effect (optional)</Label>
                    <Input
                      id={linkDateId}
                      type='date'
                      value={link.effectiveDate}
                      onChange={(event) => setLink((current) => ({ ...current, effectiveDate: event.target.value }))}
                    />
                    {link.kind === 'termination' ? (
                      <p className='text-muted-foreground text-xs'>Once signed, the contract ends on this date.</p>
                    ) : null}
                  </div>
                </div>
              ) : (
                <p className='text-muted-foreground text-sm'>Once signed, it starts a contract of its own.</p>
              )}
            </fieldset>
          ) : null}

          {!editing ? (
            <fieldset className='grid gap-4'>
              <legend className='mb-2 font-medium'>Settings</legend>
              <div className='grid gap-1.5'>
                <Label htmlFor={expiryId}>Closes</Label>
                <div className='flex flex-wrap items-center gap-2 text-sm'>
                  <Input
                    id={expiryId}
                    type='number'
                    min={1}
                    max={365}
                    className='w-24'
                    disabled={neverExpires}
                    value={expiryDays}
                    onChange={(event) => setExpiryDays(Number(event.target.value))}
                  />
                  <span>days after sending</span>
                  <label className='ml-2 flex items-center gap-2'>
                    <input type='checkbox' className='h-4 w-4' checked={neverExpires} onChange={(event) => setNeverExpires(event.target.checked)} />
                    Never closes
                  </label>
                </div>
              </div>
              <div className='grid gap-4 sm:grid-cols-3'>
                <div className='grid gap-1.5'>
                  <Label htmlFor={otpId}>Email code</Label>
                  <TristateSelect
                    id={otpId}
                    value={requireOtp}
                    onChange={setRequireOtp}
                    inheritLabel='Workspace default'
                    yes='Required'
                    no='Not required'
                  />
                </div>
                <div className='grid gap-1.5'>
                  <Label htmlFor={declineId}>Decline</Label>
                  <TristateSelect
                    id={declineId}
                    value={allowDecline}
                    onChange={setAllowDecline}
                    inheritLabel={source && !source.oneOff ? 'As the template says' : 'Workspace default'}
                    yes='Offered'
                    no='Not offered'
                  />
                </div>
                <div className='grid gap-1.5'>
                  <Label htmlFor={laterId}>Finish later</Label>
                  <TristateSelect
                    id={laterId}
                    value={saveForLater}
                    onChange={setSaveForLater}
                    inheritLabel={source && !source.oneOff ? 'As the template says' : 'Workspace default'}
                    yes='Offered'
                    no='Not offered'
                  />
                </div>
              </div>
              <p className='text-muted-foreground text-xs'>
                An email code asks each recipient for a code mailed to them before they can sign. Declining lets a recipient
                refuse, which closes the agreement.
              </p>
            </fieldset>
          ) : null}

          <div className='flex flex-wrap gap-2'>
            <Button type='button' variant='outline' onClick={() => go('recipients')}>
              Back
            </Button>
            <Button type='button' disabled={detailProblems.length > 0} onClick={() => go('review')}>
              Continue
            </Button>
          </div>
          {detailProblems.length > 0 ? (
            <ul className='text-muted-foreground list-disc pl-5 text-sm'>
              {detailProblems.map((problem) => (
                <li key={problem}>{problem}</li>
              ))}
            </ul>
          ) : null}
        </section>
      ) : null}

      {step === 'review' ? (
        <section aria-labelledby='review-heading' className='grid max-w-3xl gap-6'>
          <h2 id='review-heading' className='text-lg font-semibold'>
            Review
          </h2>
          <dl className='grid gap-3 rounded-lg border p-4 text-sm sm:grid-cols-[10rem_minmax(0,1fr)]'>
            <dt className='text-muted-foreground'>Title</dt>
            <dd>{title}</dd>
            <dt className='text-muted-foreground'>From</dt>
            <dd>
              {editing
                ? 'The draft’s documents'
                : source?.oneOff
                  ? 'Uploaded document'
                  : source
                    ? `Template “${source.template.name}”, version ${source.version.version}`
                    : ''}
            </dd>
            <dt className='text-muted-foreground'>Recipients</dt>
            <dd>
              <ul className='grid gap-1'>
                {[...parties]
                  .sort((a, b) => (a.designation === 'cc' ? 1 : 0) - (b.designation === 'cc' ? 1 : 0) || a.step - b.step)
                  .map((party) => (
                    <li key={party.id}>
                      {party.designation === 'cc' ? 'Copy' : `Step ${party.step}`} · {party.role}: {displayName(party)}{' '}
                      <span className='text-muted-foreground'>&lt;{party.email}&gt;</span>
                      {party.designation === 'approver' ? ' (approves)' : ''}
                    </li>
                  ))}
              </ul>
            </dd>
            {fields.length > 0 ? (
              <>
                <dt className='text-muted-foreground'>Filled in by you</dt>
                <dd>
                  <ul className='grid gap-1'>
                    {fields.map((field) => (
                      <li key={field.id}>
                        {field.label ?? field.id}:{' '}
                        {field.type === 'checkbox'
                          ? values[field.id] === true
                            ? 'Ticked'
                            : 'Not ticked'
                          : typeof values[field.id] === 'string' && (values[field.id] as string).trim() !== ''
                            ? String(values[field.id])
                            : '—'}
                      </li>
                    ))}
                  </ul>
                </dd>
              </>
            ) : null}
            {againstContract ? (
              <>
                <dt className='text-muted-foreground'>Contract</dt>
                <dd>
                  {link.attach
                    ? `${kindLabelOf(againstContract, link.kind)}${link.kind === 'amendment' && link.restates ? ' (restates the whole agreement)' : ''} of “${againstContract.title}”${link.effectiveDate ? `, taking effect ${link.effectiveDate}` : ''}`
                    : 'Starts a contract of its own'}
                </dd>
              </>
            ) : null}
            {!editing ? (
              <>
                <dt className='text-muted-foreground'>Closes</dt>
                <dd>{neverExpires ? 'Never' : `${expiryDays} days after sending`}</dd>
              </>
            ) : null}
          </dl>

          {cleared.length > 0 ? (
            <Alert variant='destructive'>
              <AlertDescription>
                A saved value cannot be removed from a draft: {cleared.join(', ')}. Enter a new value, or discard this draft and
                start a new agreement.
              </AlertDescription>
            </Alert>
          ) : null}

          {missing.length > 0 ? (
            <Alert>
              <AlertDescription>
                Still to fill in before it can be sent: {missing.join(', ')}. You can save it as a draft now.
              </AlertDescription>
            </Alert>
          ) : null}

          <p className='text-muted-foreground text-sm'>
            Sending emails each recipient in the first step a link to review and sign. People sign electronically; the finished
            PDF is sealed with this service’s own certificate.
          </p>

          <div className='flex flex-wrap gap-2'>
            <Button type='button' variant='outline' disabled={busy !== null || savedDraftEditUrl !== null} onClick={() => go('details')}>
              Back
            </Button>
            <Button
              type='button'
              variant='outline'
              disabled={busy !== null || cleared.length > 0 || savedDraftEditUrl !== null}
              onClick={() => void submit(false)}
            >
              {editing ? 'Save draft' : 'Save as draft'}
            </Button>
            <Button
              type='button'
              disabled={busy !== null || missing.length > 0 || cleared.length > 0 || savedDraftEditUrl !== null}
              onClick={() => void submit(true)}
            >
              Send for signature
            </Button>
          </div>
        </section>
      ) : null}
    </div>
  );
}

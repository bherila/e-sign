import { useId, useRef, useState } from 'react';

import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { RequestError, requestJson } from '@/lib/requestJson';

export interface BrandingLogo {
  url: string;
  width: number | null;
  height: number | null;
}

export interface BrandingState {
  workspace: { publicId: string; name: string };
  branding: {
    displayName: string | null;
    emailFromName: string | null;
    emailReplyTo: string | null;
    supportText: string | null;
    logo: BrandingLogo | null;
  };
  defaults: { displayName: string; supportText: string | null; productName: string };
  preview: {
    name: string;
    productName: string;
    logoUrl: string | null;
    supportText: string | null;
    emailFromName: string | null;
    emailReplyTo: string | null;
  };
  limits: {
    logoMaxBytes: number;
    logoMaxWidth: number;
    logoMaxHeight: number;
    text: Record<'display_name' | 'email_from_name' | 'email_reply_to' | 'support_text', number>;
  };
  urls: { branding: string; logo: string };
}

interface BrandingPanelProps {
  initial: BrandingState;
}

interface FormValues {
  display_name: string;
  email_from_name: string;
  email_reply_to: string;
  support_text: string;
}

function valuesFrom(state: BrandingState): FormValues {
  return {
    display_name: state.branding.displayName ?? '',
    email_from_name: state.branding.emailFromName ?? '',
    email_reply_to: state.branding.emailReplyTo ?? '',
    support_text: state.branding.supportText ?? '',
  };
}

interface TextFieldProps {
  name: keyof FormValues;
  label: string;
  hint: string;
  value: string;
  placeholder?: string | undefined;
  maxLength: number;
  error?: string | undefined;
  multiline?: boolean | undefined;
  type?: string | undefined;
  onChange: (name: keyof FormValues, value: string) => void;
}

function TextField({ name, label, hint, value, placeholder, maxLength, error, multiline, type, onChange }: TextFieldProps) {
  const id = useId();
  const hintId = `${id}-hint`;
  const errorId = `${id}-error`;
  const describedBy = error ? `${hintId} ${errorId}` : hintId;

  return (
    <div className='grid gap-1.5'>
      <Label htmlFor={id}>{label}</Label>
      {multiline ? (
        <Textarea
          id={id}
          name={name}
          value={value}
          placeholder={placeholder}
          maxLength={maxLength}
          rows={3}
          aria-invalid={error ? true : undefined}
          aria-describedby={describedBy}
          onChange={(event) => onChange(name, event.target.value)}
        />
      ) : (
        <Input
          id={id}
          name={name}
          type={type ?? 'text'}
          value={value}
          placeholder={placeholder}
          maxLength={maxLength}
          aria-invalid={error ? true : undefined}
          aria-describedby={describedBy}
          onChange={(event) => onChange(name, event.target.value)}
        />
      )}
      <p id={hintId} className='text-muted-foreground text-xs'>
        {hint}
      </p>
      {error ? (
        <p id={errorId} className='text-destructive text-sm'>
          {error}
        </p>
      ) : null}
    </div>
  );
}

/**
 * How recipients see this workspace's agreements: the name, a logo, who mail appears to come
 * from, and a contact line. A blank field means "use the default", and the form says what that
 * default is. The preview is resolved by the server exactly as signing pages and mail resolve it.
 */
export default function BrandingPanel({ initial }: BrandingPanelProps) {
  const [state, setState] = useState<BrandingState>(initial);
  const [values, setValues] = useState<FormValues>(() => valuesFrom(initial));
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<RequestError | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [logoBusy, setLogoBusy] = useState(false);
  const [logoError, setLogoError] = useState<string | null>(null);
  const fileInput = useRef<HTMLInputElement | null>(null);
  const logoInputId = useId();

  const dirty = JSON.stringify(values) !== JSON.stringify(valuesFrom(state));

  function change(name: keyof FormValues, value: string): void {
    setValues((current) => ({ ...current, [name]: value }));
    setNotice(null);
  }

  async function save(event: React.FormEvent): Promise<void> {
    event.preventDefault();
    setSaving(true);
    setError(null);
    setNotice(null);

    try {
      const next = await requestJson<BrandingState>(state.urls.branding, 'PUT', {
        display_name: values.display_name,
        email_from_name: values.email_from_name,
        email_reply_to: values.email_reply_to,
        support_text: values.support_text,
      });
      setState(next);
      setValues(valuesFrom(next));
      setNotice('Saved. New pages and messages use these settings.');
    } catch (failure) {
      setError(failure instanceof RequestError ? failure : new RequestError('The settings could not be saved.', 0));
    } finally {
      setSaving(false);
    }
  }

  async function uploadLogo(file: File): Promise<void> {
    setLogoBusy(true);
    setLogoError(null);

    if (file.size > state.limits.logoMaxBytes) {
      setLogoError(`The logo is larger than ${Math.floor(state.limits.logoMaxBytes / 1024)} KB. Export a smaller PNG or JPEG.`);
      setLogoBusy(false);
      return;
    }

    const form = new FormData();
    form.append('logo', file);

    try {
      setState(await requestJson<BrandingState>(state.urls.logo, 'POST', form));
    } catch (failure) {
      setLogoError(
        failure instanceof RequestError ? failure.forField('logo') ?? failure.message : 'The logo could not be uploaded.',
      );
    } finally {
      setLogoBusy(false);
      if (fileInput.current) {
        fileInput.current.value = '';
      }
    }
  }

  async function removeLogo(): Promise<void> {
    setLogoBusy(true);
    setLogoError(null);

    try {
      setState(await requestJson<BrandingState>(state.urls.logo, 'DELETE'));
    } catch (failure) {
      setLogoError(failure instanceof RequestError ? failure.message : 'The logo could not be removed.');
    } finally {
      setLogoBusy(false);
    }
  }

  const limits = state.limits.text;

  return (
    <div className='grid gap-10 lg:grid-cols-[minmax(0,1fr)_20rem]'>
      <div className='grid gap-10'>
        <section aria-labelledby='logo-heading' className='grid gap-3'>
          <h2 id='logo-heading' className='text-lg font-semibold'>
            Logo
          </h2>
          <p className='text-muted-foreground text-sm'>
            Shown at the top of signing pages and messages. PNG or JPEG, up to{' '}
            {Math.floor(state.limits.logoMaxBytes / 1024)} KB and {state.limits.logoMaxWidth}×{state.limits.logoMaxHeight} pixels. A
            wide logo on a transparent background works best.
          </p>
          <div className='flex flex-wrap items-center gap-4'>
            <div className='flex h-16 min-w-32 items-center justify-center rounded-md border border-dashed px-3'>
              {state.branding.logo ? (
                <img src={state.branding.logo.url} alt={`${state.preview.name} logo`} className='max-h-12 max-w-48 object-contain' />
              ) : (
                <span className='text-muted-foreground text-sm'>No logo</span>
              )}
            </div>
            <div className='flex flex-wrap items-center gap-2'>
              <input
                ref={fileInput}
                id={logoInputId}
                type='file'
                accept='image/png,image/jpeg'
                className='sr-only'
                disabled={logoBusy}
                onChange={(event) => {
                  const file = event.target.files?.[0];
                  if (file) void uploadLogo(file);
                }}
              />
              <Button type='button' variant='outline' disabled={logoBusy} onClick={() => fileInput.current?.click()}>
                {state.branding.logo ? 'Replace logo' : 'Upload logo'}
              </Button>
              {state.branding.logo ? (
                <Button type='button' variant='ghost' disabled={logoBusy} onClick={() => void removeLogo()}>
                  Remove
                </Button>
              ) : null}
            </div>
          </div>
          {logoError ? (
            <p role='alert' className='text-destructive text-sm'>
              {logoError}
            </p>
          ) : null}
        </section>

        <form onSubmit={(event) => void save(event)} className='grid gap-6' noValidate>
          <section aria-labelledby='identity-heading' className='grid gap-5'>
            <h2 id='identity-heading' className='text-lg font-semibold'>
              Name and contact
            </h2>
            <TextField
              name='display_name'
              label='Name recipients see'
              hint={`Leave blank to use the workspace name, “${state.defaults.displayName}”.`}
              value={values.display_name}
              placeholder={state.defaults.displayName}
              maxLength={limits.display_name}
              error={error?.forField('display_name')}
              onChange={change}
            />
            <TextField
              name='support_text'
              label='Support line'
              hint={
                state.defaults.supportText
                  ? `Shown to recipients on signing pages, in messages and on the completion report. Leave blank to use “${state.defaults.supportText}”.`
                  : 'Shown to recipients on signing pages, in messages and on the completion report, for example who to contact about an agreement.'
              }
              value={values.support_text}
              placeholder={state.defaults.supportText ?? 'Questions about an agreement? Contact legal@example.test'}
              maxLength={limits.support_text}
              error={error?.forField('support_text')}
              multiline
              onChange={change}
            />
          </section>

          <section aria-labelledby='mail-heading' className='grid gap-5'>
            <h2 id='mail-heading' className='text-lg font-semibold'>
              Email
            </h2>
            <TextField
              name='email_from_name'
              label='From name'
              hint={`The name invitations and notices appear to come from. The address stays this service’s own. Leave blank to use the name recipients see.`}
              value={values.email_from_name}
              placeholder={values.display_name || state.defaults.displayName}
              maxLength={limits.email_from_name}
              error={error?.forField('email_from_name')}
              onChange={change}
            />
            <TextField
              name='email_reply_to'
              label='Reply-to address'
              hint='Where a recipient’s reply goes. Leave blank to keep this service’s default.'
              value={values.email_reply_to}
              placeholder='agreements@example.test'
              type='email'
              maxLength={limits.email_reply_to}
              error={error?.forField('email_reply_to')}
              onChange={change}
            />
          </section>

          {error && Object.keys(error.fieldErrors).length === 0 ? (
            <Alert variant='destructive'>
              <AlertDescription>{error.message}</AlertDescription>
            </Alert>
          ) : null}

          <div className='flex flex-wrap items-center gap-3'>
            <Button type='submit' disabled={saving || !dirty}>
              {saving ? 'Saving…' : 'Save changes'}
            </Button>
            {notice ? (
              <p role='status' className='text-muted-foreground text-sm'>
                {notice}
              </p>
            ) : null}
          </div>
        </form>
      </div>

      <aside aria-labelledby='preview-heading' className='grid content-start gap-3'>
        <h2 id='preview-heading' className='text-lg font-semibold'>
          What recipients see
        </h2>
        <div className='overflow-hidden rounded-lg border'>
          <div className='flex items-center gap-3 border-b px-4 py-3'>
            {state.preview.logoUrl ? (
              <img src={state.preview.logoUrl} alt='' className='max-h-8 max-w-32 object-contain' />
            ) : null}
            <span className='text-sm font-medium'>{state.preview.name}</span>
          </div>
          <div className='grid gap-2 px-4 py-4 text-sm'>
            <p className='font-medium'>Review and sign</p>
            <p className='text-muted-foreground'>
              {state.preview.name} has asked you to review and sign an agreement.
            </p>
          </div>
          <div className='border-t px-4 py-3 text-xs text-muted-foreground grid gap-1'>
            {state.preview.supportText ? <p className='whitespace-pre-line'>{state.preview.supportText}</p> : null}
            <p>The finished PDF is sealed with {state.preview.productName}’s own certificate.</p>
          </div>
        </div>
        <dl className='text-muted-foreground grid gap-1 text-xs'>
          <div>
            <dt className='inline font-medium'>Mail from: </dt>
            <dd className='inline'>{state.preview.emailFromName ?? state.preview.name}</dd>
          </div>
          <div>
            <dt className='inline font-medium'>Replies to: </dt>
            <dd className='inline'>{state.preview.emailReplyTo ?? 'this service’s default'}</dd>
          </div>
        </dl>
        <p className='text-muted-foreground text-xs'>
          Branding changes how agreements are presented, never what is signed or who seals it.
        </p>
      </aside>
    </div>
  );
}

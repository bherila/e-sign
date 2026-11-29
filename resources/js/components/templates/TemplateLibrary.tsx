import { useEffect, useState } from 'react';

import { formatDate } from '@/agreements/model';
import NewTemplateForm from '@/components/templates/NewTemplateForm';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { RequestError, requestJson } from '@/lib/requestJson';
import { fill, type Template, type TemplatePageBase } from '@/templates/model';

interface TemplateLibraryProps {
  page: TemplatePageBase;
}

/**
 * A workspace's templates. Everyone in the workspace can see them; the roles that may create
 * templates can start a new one, and senders can start an agreement from a published one.
 */
export default function TemplateLibrary({ page }: TemplateLibraryProps) {
  const [templates, setTemplates] = useState<Template[] | null>(null);
  const [showRetired, setShowRetired] = useState(false);
  const [creating, setCreating] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    setTemplates(null);

    requestJson<{ templates: Template[] }>(`${page.urls.templates}?retired=${showRetired ? 1 : 0}`)
      .then((result) => {
        if (!cancelled) setTemplates(result.templates);
      })
      .catch((failure: unknown) => {
        if (!cancelled) setError(failure instanceof RequestError ? failure.message : 'The templates could not be loaded.');
      });

    return () => {
      cancelled = true;
    };
  }, [page.urls.templates, showRetired]);

  return (
    <div className='grid gap-6'>
      <div className='flex flex-wrap items-end justify-between gap-4'>
        <div>
          <h1 className='text-2xl font-semibold tracking-tight'>Templates</h1>
          <p className='text-muted-foreground mt-1 text-sm'>
            Reusable agreements: a PDF, its parties, and where each of them fills in or signs.
          </p>
        </div>
        {page.permissions.manage && !creating ? <Button onClick={() => setCreating(true)}>New template</Button> : null}
      </div>

      {creating ? <NewTemplateForm page={page} onCancel={() => setCreating(false)} /> : null}

      <div role='group' aria-label='Show' className='flex gap-2'>
        {[
          { retired: false, label: 'In use' },
          { retired: true, label: 'Retired' },
        ].map((option) => (
          <button
            key={option.label}
            type='button'
            aria-pressed={showRetired === option.retired}
            onClick={() => setShowRetired(option.retired)}
            className={`min-h-9 rounded-full border px-3 text-sm ${
              showRetired === option.retired
                ? 'border-gray-900 bg-gray-900 text-white dark:border-gray-100 dark:bg-gray-100 dark:text-gray-900'
                : 'border-gray-300 hover:bg-gray-50 dark:border-gray-600 dark:hover:bg-gray-800'
            }`}
          >
            {option.label}
          </button>
        ))}
      </div>

      {error ? (
        <Alert variant='destructive'>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      ) : null}

      {templates === null && !error ? (
        <p className='text-muted-foreground text-sm'>Loading templates…</p>
      ) : templates !== null && templates.length === 0 ? (
        <div className='rounded-lg border border-dashed px-6 py-10 text-center'>
          <p className='font-medium'>{showRetired ? 'No retired templates.' : 'No templates yet.'}</p>
          {!showRetired && page.permissions.manage ? (
            <p className='text-muted-foreground mt-1 text-sm'>Create one from a PDF to send the same agreement again and again.</p>
          ) : null}
        </div>
      ) : templates !== null ? (
        <ul className='divide-y rounded-lg border'>
          {templates.map((template) => {
            const drafts = template.versions.filter((version) => version.status === 'draft').length;

            return (
              <li key={template.id} className='flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3'>
                <div className='min-w-0 flex-1'>
                  <a href={fill(page.urls.template, { template: template.id })} className='font-medium underline-offset-4 hover:underline'>
                    {template.name}
                  </a>
                  {template.description ? <p className='text-muted-foreground truncate text-sm'>{template.description}</p> : null}
                  <p className='text-muted-foreground text-sm'>
                    {template.current_version
                      ? `Version ${template.current_version.version}, published ${formatDate(template.current_version.published_at)}`
                      : 'Not published yet'}
                    {drafts > 0 ? ` · ${drafts} draft${drafts === 1 ? '' : 's'}` : ''}
                  </p>
                </div>
                {page.urls.newAgreement && page.permissions.send && template.current_version && !template.retired_at ? (
                  <Button asChild variant='outline' size='sm'>
                    <a href={fill(page.urls.newAgreement, { template: template.id })}>Use template</a>
                  </Button>
                ) : null}
              </li>
            );
          })}
        </ul>
      ) : null}
    </div>
  );
}

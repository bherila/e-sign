import { useId, useState } from 'react';

import PartiesEditor from '@/components/parties/PartiesEditor';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { navigate } from '@/lib/navigate';
import { RequestError, requestJson } from '@/lib/requestJson';
import { uploadDocuments } from '@/lib/uploadDocuments';
import { newParty, type Party, partyProblems, starterSchema } from '@/parties/parties';
import { fill, type Template, type TemplatePageBase, type TemplateVersionSummary } from '@/templates/model';

interface NewTemplateFormProps {
  page: TemplatePageBase;
  onCancel: () => void;
}

const MAX_DOCUMENTS = 20;

/**
 * Starting a template: a name, the PDF (or up to 20, in order), and the parties. Creating it
 * makes a draft first version and opens the field editor, where the boxes are placed. Nothing
 * is sendable until that version is published.
 */
export default function NewTemplateForm({ page, onCancel }: NewTemplateFormProps) {
  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [files, setFiles] = useState<File[]>([]);
  const [parties, setParties] = useState<Party[]>(() => {
    const first = newParty([]);
    return [{ ...first, role: 'Signer', id: 'signer' }];
  });
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const nameId = useId();
  const descriptionId = useId();
  const filesId = useId();

  const problems = [
    ...(name.trim() === '' ? ['Give the template a name.'] : []),
    ...(files.length === 0 ? ['Choose the PDF this template is built on.'] : []),
    ...partyProblems(parties, { requireContacts: false }),
  ];

  async function create(event: React.FormEvent): Promise<void> {
    event.preventDefault();

    if (problems.length > 0) {
      setError(problems.join(' '));
      return;
    }

    setError(null);

    try {
      setBusy('Creating the template…');
      const template = await requestJson<Template>(page.urls.store, 'POST', {
        name: name.trim(),
        description: description.trim() === '' ? null : description.trim(),
      });

      setBusy(files.length > 1 ? `Checking the PDFs (0 of ${files.length})…` : 'Checking the PDF…');
      const documents = await uploadDocuments(page.urls.documents, files, (done, total) =>
        setBusy(`Checking the PDFs (${done} of ${total})…`),
      );

      const [first, ...rest] = documents;
      if (!first) throw new RequestError('No document was uploaded.', 0);

      setBusy('Preparing the first version…');
      const version = await requestJson<TemplateVersionSummary>(fill(page.urls.versions, { template: template.id }), 'POST', {
        document_id: first.id,
        ...(rest.length > 0 ? { additional_document_ids: rest.map((document) => document.id) } : {}),
        field_schema: starterSchema(first.id, parties),
      });

      navigate(fill(page.urls.editor, { template: template.id, version: version.version }));
    } catch (failure) {
      setBusy(null);
      setError(
        failure instanceof RequestError
          ? [failure.message, ...Object.values(failure.fieldErrors).flat()].filter((line, index, all) => all.indexOf(line) === index).join(' ')
          : 'The template could not be created.',
      );
    }
  }

  return (
    <form onSubmit={(event) => void create(event)} className='grid gap-6 rounded-lg border p-4 sm:p-6' noValidate>
      <h2 className='text-lg font-semibold'>New template</h2>

      <div className='grid gap-1.5'>
        <Label htmlFor={nameId}>Name</Label>
        <Input id={nameId} value={name} maxLength={200} onChange={(event) => setName(event.target.value)} placeholder='Mutual NDA' />
      </div>

      <div className='grid gap-1.5'>
        <Label htmlFor={descriptionId}>Description (optional)</Label>
        <Textarea id={descriptionId} value={description} maxLength={2000} rows={2} onChange={(event) => setDescription(event.target.value)} />
      </div>

      <div className='grid gap-1.5'>
        <Label htmlFor={filesId}>PDF</Label>
        <input
          id={filesId}
          type='file'
          accept='application/pdf'
          multiple
          className='text-sm file:mr-3 file:rounded-md file:border file:bg-transparent file:px-3 file:py-1.5'
          onChange={(event) => setFiles(Array.from(event.target.files ?? []).slice(0, MAX_DOCUMENTS))}
        />
        <p className='text-muted-foreground text-xs'>
          One PDF, or up to {MAX_DOCUMENTS} that are signed together, in the order chosen. Encrypted, already-signed and form-filled
          PDFs are refused with the reason.
        </p>
        {files.length > 1 ? (
          <ol className='text-muted-foreground list-decimal pl-5 text-sm'>
            {files.map((file) => (
              <li key={`${file.name}-${file.size}`}>{file.name}</li>
            ))}
          </ol>
        ) : null}
      </div>

      <section className='grid gap-2' aria-labelledby='new-template-parties'>
        <h3 id='new-template-parties' className='font-medium'>
          Parties
        </h3>
        <p className='text-muted-foreground text-sm'>
          The roles every agreement from this template has. Names and addresses are entered when it is sent.
        </p>
        <PartiesEditor parties={parties} onChange={setParties} withContacts={false} disabled={busy !== null} />
      </section>

      {error ? (
        <Alert variant='destructive'>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      ) : null}

      <div className='flex flex-wrap items-center gap-3'>
        <Button type='submit' disabled={busy !== null}>
          {busy ?? 'Create and place fields'}
        </Button>
        <Button type='button' variant='ghost' disabled={busy !== null} onClick={onCancel}>
          Cancel
        </Button>
      </div>
    </form>
  );
}

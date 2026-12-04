import { useId, useState } from 'react';

import PartiesEditor from '@/components/parties/PartiesEditor';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { failureText, startOneOff } from '@/lib/oneOff';
import { uploadDocuments } from '@/lib/uploadDocuments';
import { newParty, type Party, partyProblems } from '@/parties/parties';

interface UploadSourceProps {
  urls: {
    templatesStore: string;
    documents: string;
    versions: string;
    editor: string;
    /** Where the editor's "continue" link returns to, with `__TEMPLATE__`. */
    resume: string;
  };
}

const MAX_DOCUMENTS = 20;

/**
 * Sending a PDF once, without a saved template.
 *
 * Fields are placed in the same editor templates use, so the PDFs, their parties and the fields
 * become a one-off template behind the scenes: it is created here, its first version is drafted
 * with the parties chosen below, the editor opens, and "Continue" there brings the sender back
 * to this flow with it. Once the agreement is created the one-off template is retired, so it
 * does not crowd the library; it stays restorable if it turns out to be worth keeping.
 */
export default function UploadSource({ urls }: UploadSourceProps) {
  const [title, setTitle] = useState('');
  const [files, setFiles] = useState<File[]>([]);
  const [parties, setParties] = useState<Party[]>(() => [{ ...newParty([]), id: 'signer', role: 'Signer' }]);
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const titleId = useId();
  const filesId = useId();

  const problems = [
    ...(title.trim() === '' ? ['Give the agreement a title.'] : []),
    ...(files.length === 0 ? ['Choose the PDF to send.'] : []),
    ...partyProblems(parties, { requireContacts: false }),
  ];

  async function start(event: React.FormEvent): Promise<void> {
    event.preventDefault();

    if (problems.length > 0) {
      setError(problems.join(' '));
      return;
    }

    setError(null);

    try {
      setBusy('Checking the PDF…');
      const documents = await uploadDocuments(urls.documents, files, (done, total) => setBusy(`Checking the PDFs (${done} of ${total})…`));

      setBusy('Preparing the fields…');
      await startOneOff(urls, title, documents, parties);
    } catch (failure) {
      setBusy(null);
      setError(failureText(failure, 'The PDF could not be prepared.'));
    }
  }

  return (
    <form onSubmit={(event) => void start(event)} className='grid gap-5 rounded-lg border p-4 sm:p-6' noValidate aria-labelledby='upload-heading'>
      <div>
        <h2 id='upload-heading' className='text-lg font-semibold'>
          Or upload a PDF to send once
        </h2>
        <p className='text-muted-foreground mt-1 text-sm'>
          Choose the parties here, place where each of them fills in or signs, then come back to enter who they are.
        </p>
      </div>

      <div className='grid gap-1.5'>
        <Label htmlFor={titleId}>Title</Label>
        <Input id={titleId} value={title} maxLength={200} onChange={(event) => setTitle(event.target.value)} placeholder='Consulting agreement — Acme' />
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
        <p className='text-muted-foreground text-xs'>One PDF, or up to {MAX_DOCUMENTS} signed together in the order chosen.</p>
      </div>

      <div className='grid gap-2'>
        <h3 className='font-medium'>Parties</h3>
        <PartiesEditor parties={parties} onChange={setParties} withContacts={false} disabled={busy !== null} />
      </div>

      {error ? (
        <Alert variant='destructive'>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      ) : null}

      <div>
        <Button type='submit' disabled={busy !== null}>
          {busy ?? 'Upload and place fields'}
        </Button>
      </div>
    </form>
  );
}

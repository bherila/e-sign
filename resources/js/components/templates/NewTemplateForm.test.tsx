import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { navigate } from '@/lib/navigate';

import NewTemplateForm from './NewTemplateForm';

jest.mock('@/lib/navigate', () => ({ navigate: jest.fn() }));

const page = {
  workspace: { publicId: 'W', name: 'Synthetic Workspace' },
  permissions: { manage: true, send: true },
  urls: {
    templates: '/w/templates',
    store: '/w/templates',
    documents: '/w/documents',
    template: '/w/templates/__TEMPLATE__',
    versions: '/w/templates/__TEMPLATE__/versions',
    version: '/w/templates/__TEMPLATE__/versions/__VERSION__',
    publish: '/w/templates/__TEMPLATE__/versions/__VERSION__/publish',
    editor: '/w/templates/__TEMPLATE__/versions/__VERSION__/editor',
    newAgreement: null,
  },
};

describe('NewTemplateForm', () => {
  it('creates the template, uploads the PDF, drafts version 1 with the parties, and opens the editor', async () => {
    const calls: { url: string; body: unknown }[] = [];
    globalThis.fetch = jest.fn(async (url: string, init?: RequestInit) => {
      calls.push({ url, body: init?.body instanceof FormData ? 'form' : typeof init?.body === 'string' ? JSON.parse(init.body) : null });

      const body =
        url === '/w/templates'
          ? { id: 'T1', name: 'Mutual NDA' }
          : url === '/w/documents'
            ? { id: 'D1', title: 'nda', status: 'ready', page_count: 2 }
            : { id: 'V1', version: 1 };

      return { ok: true, status: 201, text: async () => JSON.stringify(body) };
    }) as unknown as typeof fetch;

    render(<NewTemplateForm page={page} onCancel={() => undefined} />);

    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Mutual NDA' } });
    fireEvent.change(screen.getByLabelText('PDF'), {
      target: { files: [new File(['%PDF-1.7'], 'nda.pdf', { type: 'application/pdf' })] },
    });
    fireEvent.click(screen.getByRole('button', { name: 'Add someone to copy' }));
    fireEvent.click(screen.getByRole('button', { name: 'Create and place fields' }));

    await waitFor(() => expect(navigate).toHaveBeenCalledWith('/w/templates/T1/versions/1/editor'));

    expect(calls.map((call) => call.url)).toEqual(['/w/templates', '/w/documents', '/w/templates/T1/versions']);
    expect(calls[2]?.body).toMatchObject({
      document_id: 'D1',
      field_schema: {
        schema_version: '1.2',
        document_id: 'D1',
        signing_order: [['signer']],
        fields: [],
        recipients: [
          { id: 'signer', role: 'Signer', email: 'signer@placeholder.invalid' },
          { id: 'copy_1', role: 'Copy 1', designation: 'cc', email: 'copy-1@placeholder.invalid' },
        ],
      },
    });
  });
});

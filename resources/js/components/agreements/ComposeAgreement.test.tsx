import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { navigate } from '@/lib/navigate';
import type { FieldSchemaDocument } from '@/schema/fieldSchema';

import ComposeAgreement, { type ComposePage, contractPayload } from './ComposeAgreement';

jest.mock('@/lib/navigate', () => ({ navigate: jest.fn() }));

/**
 * The new-agreement flow end to end against a mocked server: choose a template, fill in the
 * recipients, the sender's field and the title, and send. What is pinned is the request the
 * page makes — the same body `POST /workspaces/{w}/agreements` validates — and that a refused
 * send keeps the page with every problem listed.
 */

const page: ComposePage = {
  mode: 'create',
  workspace: { publicId: 'W', name: 'Synthetic Workspace' },
  defaults: { expiresInHours: 168, requireOtp: null, allowDecline: null, showSaveForLater: null },
  urls: {
    list: '/w/agreements',
    store: '/w/agreements',
    templates: '/w/templates',
    template: '/w/templates/__TEMPLATE__',
    version: '/w/templates/__TEMPLATE__/versions/__VERSION__',
    documents: '/w/documents',
    templatesStore: '/w/templates',
    versions: '/w/templates/__TEMPLATE__/versions',
    publish: '/w/templates/__TEMPLATE__/versions/__VERSION__/publish',
    editor: '/w/templates/__TEMPLATE__/versions/__VERSION__/editor',
    resume: '/w/agreements/new?oneoff=__TEMPLATE__',
    drafts: '/w/drafts',
    draftsStore: '/w/drafts',
    draft: '/w/drafts/__DRAFT__',
    draftsPreview: '/w/drafts/preview',
    draftsRender: '/w/drafts/render',
  },
};

const template = {
  id: 'T1',
  name: 'Synthetic NDA',
  description: null,
  allow_decline: null,
  show_save_for_later: null,
  retired_at: null,
  current_version: { id: 'V1', version: 1, published_at: '2026-11-01T00:00:00Z' },
  versions: [],
  created_at: null,
  updated_at: null,
};

const version = {
  id: 'V1',
  version: 1,
  status: 'published',
  published_at: '2026-11-01T00:00:00Z',
  field_schema: {
    schema_version: '1.2',
    document_id: 'doc',
    coordinate_space: { unit: 'pt', origin: 'top-left', page_box: 'crop', rotation: 'displayed', page_index_base: 1 },
    recipients: [
      { id: 'buyer', name: 'Buyer', email: 'buyer@placeholder.invalid', role: 'Buyer' },
      { id: 'seller', name: 'Seller', email: 'seller@placeholder.invalid', role: 'Seller' },
    ],
    signing_order: [['buyer'], ['seller']],
    fields: [
      {
        id: 'effective_date',
        recipient_id: 'buyer',
        type: 'agreement_date',
        page: 1,
        rect: { x: 10, y: 10, width: 100, height: 20 },
        required: true,
        read_only: true,
        label: 'Effective date',
      },
    ],
  },
};

type Handler = (url: string, init?: RequestInit) => { status: number; body: unknown };

function mockFetch(handler: Handler): jest.Mock {
  const mock = jest.fn(async (input: string, init?: RequestInit) => {
    const { status, body } = handler(input, init);
    // jsdom has no Response; requestJson reads only these three members.
    return { ok: status >= 200 && status < 300, status, text: async () => JSON.stringify(body) };
  });
  globalThis.fetch = mock as unknown as typeof fetch;
  return mock;
}

function fillByLabel(label: string | RegExp, value: string, index = 0): void {
  const input = screen.getAllByLabelText(label)[index];
  if (!input) throw new Error(`No input labelled ${String(label)}`);
  fireEvent.change(input, { target: { value } });
}

async function reachReview(): Promise<void> {
  fireEvent.click(await screen.findByRole('button', { name: /Synthetic NDA/ }));
  await screen.findByText('Who is this agreement with?');

  fillByLabel('Name', 'Dana Buyer', 0);
  fillByLabel('Email', 'dana@buyer.example.test', 0);
  fillByLabel('Name', 'Sam Seller', 1);
  fillByLabel('Email', 'sam@seller.example.test', 1);
  fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

  await screen.findByText('Filled in by you');
  fillByLabel(/Effective date/, '2026-12-01');
  fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

  await screen.findByRole('heading', { name: 'Review' });
}

describe('ComposeAgreement', () => {
  const assign = navigate as jest.Mock;

  beforeAll(() => {
    window.scrollTo = jest.fn();
  });

  beforeEach(() => assign.mockReset());

  it('sends a template agreement with the contacts, the sender’s value and the template version', async () => {
    const fetch = mockFetch((url, init) => {
      if (url.startsWith('/w/templates?')) return { status: 200, body: { templates: [template] } };
      if (url === '/w/templates/T1/versions/1') return { status: 200, body: version };
      if (url === '/w/agreements' && init?.method === 'POST') return { status: 201, body: { url: '/w/agreements/E1' } };
      return { status: 404, body: {} };
    });

    render(<ComposeAgreement page={page} />);
    await reachReview();

    // Nothing can be sent while a required value is missing; here everything is in place.
    fireEvent.click(screen.getByRole('button', { name: 'Send for signature' }));

    await waitFor(() => expect(assign).toHaveBeenCalledWith('/w/agreements/E1'));

    const post = fetch.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST');
    const sent = (post?.[1] as RequestInit | undefined)?.body;
    const body = JSON.parse(typeof sent === 'string' ? sent : '{}') as Record<string, unknown>;

    expect(body).toMatchObject({
      template_version_id: 'V1',
      title: 'Synthetic NDA',
      expires_in_hours: 168,
      send: true,
      values: { effective_date: '2026-12-01' },
      recipients: [
        { id: 'buyer', name: 'Dana Buyer', email: 'dana@buyer.example.test' },
        { id: 'seller', name: 'Sam Seller', email: 'sam@seller.example.test' },
      ],
      copies: [],
    });
    // Omitted means "copy the template's choice"; the page never sends a default it did not choose.
    expect(body).not.toHaveProperty('allow_decline');
    expect(body).not.toHaveProperty('require_otp');
  });

  it('keeps the page and lists every problem when the send is refused', async () => {
    mockFetch((url, init) => {
      if (url.startsWith('/w/templates?')) return { status: 200, body: { templates: [template] } };
      if (url === '/w/templates/T1/versions/1') return { status: 200, body: version };
      if (init?.method === 'POST') {
        return {
          status: 422,
          body: {
            error: {
              code: 'send_preconditions_failed',
              message: 'The draft was saved, but it cannot be sent yet.',
              details: {
                problems: [{ code: 'x', message: 'Recipient "seller" has no usable email address.' }],
                draft_url: '/w/agreements/E2',
                edit_url: '/w/agreements/E2/edit',
              },
            },
          },
        };
      }
      return { status: 404, body: {} };
    });

    render(<ComposeAgreement page={page} />);
    await reachReview();
    fireEvent.click(screen.getByRole('button', { name: 'Send for signature' }));

    expect(await screen.findByText('The draft was saved, but it cannot be sent yet.')).toBeInTheDocument();
    expect(screen.getByText('Recipient "seller" has no usable email address.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Fix it in the saved draft' })).toHaveAttribute('href', '/w/agreements/E2/edit');
    expect(assign).not.toHaveBeenCalled();

    // The draft exists now: nothing on this page may create a second one.
    expect(screen.getByRole('button', { name: 'Send for signature' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Save as draft' })).toBeDisabled();
  });

  it('will not continue past recipients while a party has no address', async () => {
    mockFetch((url) => {
      if (url.startsWith('/w/templates?')) return { status: 200, body: { templates: [template] } };
      if (url === '/w/templates/T1/versions/1') return { status: 200, body: version };
      return { status: 404, body: {} };
    });

    render(<ComposeAgreement page={page} />);
    fireEvent.click(await screen.findByRole('button', { name: /Synthetic NDA/ }));
    await screen.findByText('Who is this agreement with?');

    expect(screen.getByRole('button', { name: 'Continue' })).toBeDisabled();
    expect(screen.getByText('Buyer needs an email address.')).toBeInTheDocument();
  });
  it('on a draft, offers no new copies and refuses to drop a saved value', async () => {
    const draftPage: ComposePage = {
      ...page,
      mode: 'edit',
      draft: {
        envelope: {
          id: 'E3',
          title: 'Synthetic NDA',
          signing_mode: 'sequential',
          expires_in_hours: 168,
          recipients: [
            { id: 'r1', schema_recipient_id: 'buyer', name: 'Dana Buyer', email: 'dana@buyer.example.test', designation: 'signer', order_index: 1, state: 'pending', signed_at: null, declined_at: null, decline_reason: null, invited_at: null, last_reminded_at: null },
            { id: 'r2', schema_recipient_id: 'seller', name: 'Sam Seller', email: 'sam@seller.example.test', designation: 'signer', order_index: 2, state: 'pending', signed_at: null, declined_at: null, decline_reason: null, invited_at: null, last_reminded_at: null },
          ],
        },
        fieldSchema: version.field_schema as unknown as FieldSchemaDocument,
        values: { effective_date: '2026-12-01' },
        updateUrl: '/w/agreements/E3',
        detailUrl: '/w/agreements/E3',
      },
    };

    render(<ComposeAgreement page={draftPage} />);

    expect(screen.queryByRole('button', { name: 'Add someone to copy' })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

    await screen.findByText('Filled in by you');
    fillByLabel(/Effective date/, '');
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

    expect(await screen.findByText(/A saved value cannot be removed from a draft: Effective date/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Save draft' })).toBeDisabled();
  });

  describe('sent against a contract', () => {
    const againstPage: ComposePage = {
      ...page,
      contract: {
        id: 'C1',
        title: 'Synthetic supply agreement',
        reference: 'SYN-1',
        kinds: [
          { value: 'amendment', label: 'Amendment' },
          { value: 'renewal', label: 'Renewal' },
          { value: 'termination', label: 'Termination' },
        ],
      },
    };

    function server(): jest.Mock {
      return mockFetch((url, init) => {
        if (url.startsWith('/w/templates?')) return { status: 200, body: { templates: [template] } };
        if (url === '/w/templates/T1/versions/1') return { status: 200, body: version };
        if (url === '/w/agreements' && init?.method === 'POST') return { status: 201, body: { url: '/w/agreements/E1' } };
        return { status: 404, body: {} };
      });
    }

    function postedBody(fetch: jest.Mock): Record<string, unknown> {
      const post = fetch.mock.calls.find(([, init]) => (init as RequestInit | undefined)?.method === 'POST');
      const sent = (post?.[1] as RequestInit | undefined)?.body;

      return JSON.parse(typeof sent === 'string' ? sent : '{}') as Record<string, unknown>;
    }

    it('names the contract, asks what the agreement is in it, and sends that with the agreement', async () => {
      const fetch = server();

      render(<ComposeAgreement page={againstPage} />);
      expect(screen.getByText('For the contract “Synthetic supply agreement” (ref. SYN-1).')).toBeInTheDocument();

      fireEvent.click(await screen.findByRole('button', { name: /Synthetic NDA/ }));
      await screen.findByText('Who is this agreement with?');
      fillByLabel('Name', 'Dana Buyer', 0);
      fillByLabel('Email', 'dana@buyer.example.test', 0);
      fillByLabel('Name', 'Sam Seller', 1);
      fillByLabel('Email', 'sam@seller.example.test', 1);
      fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

      await screen.findByText('Filled in by you');
      fillByLabel(/Effective date/, '2026-12-01');
      fireEvent.change(screen.getByLabelText('As'), { target: { value: 'termination' } });
      expect(screen.getByText('Once signed, the contract ends on this date.')).toBeInTheDocument();
      fillByLabel('Takes effect (optional)', '2027-03-31');
      fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

      await screen.findByRole('heading', { name: 'Review' });
      expect(screen.getByText('Termination of “Synthetic supply agreement”, taking effect 2027-03-31')).toBeInTheDocument();

      fireEvent.click(screen.getByRole('button', { name: 'Send for signature' }));
      await waitFor(() => expect(navigate).toHaveBeenCalledWith('/w/agreements/E1'));

      expect(postedBody(fetch).contract).toEqual({ id: 'C1', kind: 'termination', restates: false, effective_date: '2027-03-31' });
    });

    it('can start a contract of its own after all', async () => {
      const fetch = server();

      render(<ComposeAgreement page={againstPage} />);
      fireEvent.click(await screen.findByRole('button', { name: /Synthetic NDA/ }));
      await screen.findByText('Who is this agreement with?');
      fillByLabel('Name', 'Dana Buyer', 0);
      fillByLabel('Email', 'dana@buyer.example.test', 0);
      fillByLabel('Name', 'Sam Seller', 1);
      fillByLabel('Email', 'sam@seller.example.test', 1);
      fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

      await screen.findByText('Filled in by you');
      fillByLabel(/Effective date/, '2026-12-01');
      fireEvent.click(screen.getByLabelText('When signed, add it to “Synthetic supply agreement”'));
      expect(screen.getByText('Once signed, it starts a contract of its own.')).toBeInTheDocument();
      fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

      await screen.findByRole('heading', { name: 'Review' });
      expect(screen.getByText('Starts a contract of its own')).toBeInTheDocument();
      fireEvent.click(screen.getByRole('button', { name: 'Save as draft' }));
      await waitFor(() => expect(navigate).toHaveBeenCalled());

      expect(postedBody(fetch)).not.toHaveProperty('contract');
    });

    it('builds the contract object only from what applies', () => {
      const contract = againstPage.contract ?? null;

      expect(contractPayload(contract, { attach: true, kind: 'amendment', restates: true, effectiveDate: '' })).toEqual({
        id: 'C1',
        kind: 'amendment',
        restates: true,
      });
      expect(contractPayload(contract, { attach: true, kind: 'renewal', restates: true, effectiveDate: '2027-01-01' })).toEqual({
        id: 'C1',
        kind: 'renewal',
        restates: false,
        effective_date: '2027-01-01',
      });
      expect(contractPayload(contract, { attach: false, kind: 'renewal', restates: false, effectiveDate: '' })).toBeNull();
      expect(contractPayload(null, { attach: true, kind: 'renewal', restates: false, effectiveDate: '' })).toBeNull();
    });
  });
});

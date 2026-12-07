import { useId, useState } from 'react';

import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { RequestError, requestJson } from '@/lib/requestJson';

export interface AgentSettings {
  maySend: boolean;
}

/** The parts of the Settings page's state this panel reads; the server answers with all of it. */
export interface AgentSettingsState {
  agents: AgentSettings;
  urls: { agents: string };
}

interface AgentsPanelProps {
  initial: AgentSettingsState;
}

/**
 * "Agents may send envelopes": whether an agent connected through the MCP endpoint may send,
 * cancel and resend invitations, or only prepare drafts a person sends. Off unless an owner or
 * administrator turns it on; every change is audited by the server. Saved as soon as it is
 * changed, and the box shows what the server stored, never what was clicked.
 */
export default function AgentsPanel({ initial }: AgentsPanelProps) {
  const [maySend, setMaySend] = useState<boolean>(initial.agents.maySend);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const hintId = useId();

  async function change(next: boolean): Promise<void> {
    setSaving(true);
    setError(null);
    setNotice(null);

    try {
      const saved = await requestJson<AgentSettingsState>(initial.urls.agents, 'PUT', { agents_may_send: next });
      setMaySend(saved.agents.maySend);
      setNotice(
        saved.agents.maySend
          ? 'Saved. Agents with a credential for this workspace may now send, cancel and resend invitations.'
          : 'Saved. Agents may prepare drafts; a person sends them.',
      );
    } catch (failure) {
      setError(failure instanceof RequestError ? failure.message : 'The setting could not be saved.');
    } finally {
      setSaving(false);
    }
  }

  return (
    <section aria-labelledby='agents-heading' className='mt-12 grid max-w-3xl gap-3'>
      <h2 id='agents-heading' className='text-lg font-semibold'>
        Agents
      </h2>
      <p className='text-muted-foreground text-sm'>
        An agent connected to this workspace through its MCP endpoint, with a service credential, can read agreements and
        prepare drafts from templates. Whether it may also send them is up to you.
      </p>
      <Label className='text-sm font-medium'>
        <Checkbox
          checked={maySend}
          disabled={saving}
          aria-describedby={hintId}
          onCheckedChange={(checked) => void change(checked === true)}
        />
        Agents may send envelopes
      </Label>
      <p id={hintId} className='text-muted-foreground text-xs'>
        When on, an agent may send a draft for signature, cancel an envelope and resend an invitation, each of which emails
        people. When off, it prepares drafts and a person sends them from Agreements. Signing is never an agent&rsquo;s: a
        recipient signs, as a person. This does not change what an integration calling the REST API may do.
      </p>
      {error ? (
        <p role='alert' className='text-destructive text-sm'>
          {error}
        </p>
      ) : null}
      {notice ? (
        <p role='status' className='text-muted-foreground text-sm'>
          {notice}
        </p>
      ) : null}
    </section>
  );
}

import { useId, useState } from 'react';

import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { RequestError, requestJson } from '@/lib/requestJson';

export interface AgentSettings {
  maySend: boolean;
  mcpEnabled: boolean;
}

/** The parts of the Settings page's state this panel reads; the server answers with all of it. */
export interface AgentSettingsState {
  agents: AgentSettings;
  urls: { agents: string; mcpAccess: string; connectedAgents: string };
}

interface AgentsPanelProps {
  initial: AgentSettingsState;
}

type Setting = 'mcpEnabled' | 'maySend';

/**
 * The workspace's two agent settings, each saved as soon as it is changed and each shown as the
 * server stored it, never as it was clicked. The server audits every change.
 *
 * - "MCP access": whether agents may reach the workspace's MCP endpoint at all. On unless an
 *   owner or administrator turns it off; off, every agent of the workspace gets a 404 there.
 * - "Agents may send envelopes": whether such an agent may send, cancel and resend invitations,
 *   or only prepare drafts a person sends. Off unless turned on.
 */
export default function AgentsPanel({ initial }: AgentsPanelProps) {
  const [settings, setSettings] = useState<AgentSettings>(initial.agents);
  const [saving, setSaving] = useState<Setting | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const accessHintId = useId();
  const sendHintId = useId();

  async function change(setting: Setting, next: boolean): Promise<void> {
    setSaving(setting);
    setError(null);
    setNotice(null);

    try {
      const saved =
        setting === 'mcpEnabled'
          ? await requestJson<AgentSettingsState>(initial.urls.mcpAccess, 'PUT', { mcp_enabled: next })
          : await requestJson<AgentSettingsState>(initial.urls.agents, 'PUT', { agents_may_send: next });
      setSettings(saved.agents);
      setNotice(noticeFor(setting, saved.agents));
    } catch (failure) {
      setError(failure instanceof RequestError ? failure.message : 'The setting could not be saved.');
    } finally {
      setSaving(null);
    }
  }

  return (
    <section aria-labelledby='agents-heading' className='mt-12 grid max-w-3xl gap-3'>
      <h2 id='agents-heading' className='text-lg font-semibold'>
        Agents
      </h2>
      <p className='text-muted-foreground text-sm'>
        An agent connected to this workspace through its MCP endpoint, with a service credential or a person&rsquo;s own
        connection, can read agreements and prepare drafts from templates. See and disconnect them under{' '}
        <a href={initial.urls.connectedAgents} className='underline underline-offset-4'>
          Connected agents
        </a>
        .
      </p>
      <Label className='text-sm font-medium'>
        <Checkbox
          checked={settings.mcpEnabled}
          disabled={saving !== null}
          aria-describedby={accessHintId}
          onCheckedChange={(checked) => void change('mcpEnabled', checked === true)}
        />
        MCP access
      </Label>
      <p id={accessHintId} className='text-muted-foreground text-xs'>
        When off, the MCP endpoint answers every agent of this workspace as if it did not exist, whatever its credential
        or connection, until it is turned back on; nothing is revoked. Integrations calling the REST API are not
        affected.
      </p>
      <Label className='text-sm font-medium'>
        <Checkbox
          checked={settings.maySend}
          disabled={saving !== null}
          aria-describedby={sendHintId}
          onCheckedChange={(checked) => void change('maySend', checked === true)}
        />
        Agents may send envelopes
      </Label>
      <p id={sendHintId} className='text-muted-foreground text-xs'>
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

function noticeFor(setting: Setting, saved: AgentSettings): string {
  if (setting === 'mcpEnabled') {
    return saved.mcpEnabled
      ? 'Saved. Agents of this workspace may reach its MCP endpoint again.'
      : 'Saved. The MCP endpoint now answers every agent of this workspace as if it did not exist.';
  }

  return saved.maySend
    ? 'Saved. Agents with a credential for this workspace may now send, cancel and resend invitations.'
    : 'Saved. Agents may prepare drafts; a person sends them.';
}

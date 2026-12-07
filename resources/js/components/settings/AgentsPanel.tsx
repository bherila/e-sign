import { useId, useState } from 'react';

import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { RequestError, requestJson } from '@/lib/requestJson';

export interface AgentSettings {
  mcpEnabled: boolean;
}

/** The parts of the Settings page's state this panel reads; the server answers with all of it. */
export interface AgentSettingsState {
  agents: AgentSettings;
  urls: { mcpAccess: string; connectedAgents: string };
}

interface AgentsPanelProps {
  initial: AgentSettingsState;
}

/**
 * The workspace's agent setting, "MCP access": whether agents may reach the workspace's MCP
 * endpoint at all. On unless an owner or administrator turns it off; off, every agent of the
 * workspace gets a 404 there. Saved as soon as it is changed and shown as the server stored it,
 * never as it was clicked; the server audits every change.
 *
 * What each person's agents may do, and whether each service credential may send, is set on the
 * members and Connected agents pages, not here.
 */
export default function AgentsPanel({ initial }: AgentsPanelProps) {
  const [settings, setSettings] = useState<AgentSettings>(initial.agents);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const accessHintId = useId();

  async function change(next: boolean): Promise<void> {
    setSaving(true);
    setError(null);
    setNotice(null);

    try {
      const saved = await requestJson<AgentSettingsState>(initial.urls.mcpAccess, 'PUT', { mcp_enabled: next });
      setSettings(saved.agents);
      setNotice(
        saved.agents.mcpEnabled
          ? 'Saved. Agents of this workspace may reach its MCP endpoint again.'
          : 'Saved. The MCP endpoint now answers every agent of this workspace as if it did not exist.',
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
        An agent connected to this workspace through its MCP endpoint, with a service credential or a person&rsquo;s own
        connection, can read agreements and prepare drafts from templates. See and disconnect them, and decide which
        service credentials may send, under{' '}
        <a href={initial.urls.connectedAgents} className='underline underline-offset-4'>
          Connected agents
        </a>
        ; who may connect agents and whose agents may send is set for each person on the members page.
      </p>
      <Label className='text-sm font-medium'>
        <Checkbox
          checked={settings.mcpEnabled}
          disabled={saving}
          aria-describedby={accessHintId}
          onCheckedChange={(checked) => void change(checked === true)}
        />
        MCP access
      </Label>
      <p id={accessHintId} className='text-muted-foreground text-xs'>
        When off, the MCP endpoint answers every agent of this workspace as if it did not exist, whatever its credential
        or connection, until it is turned back on; nothing is revoked. Integrations calling the REST API are not
        affected.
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

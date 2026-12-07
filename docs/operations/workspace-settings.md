# Workspace settings

What a workspace's owners and administrators change for the workspace as a whole, on its
**Settings** page.

| | |
|---|---|
| Page | `/workspaces/{workspace}/settings` |
| Who can use it | the workspace's owners and administrators (the `update` workspace permission); anyone else is refused |
| Code | `App\Http\Controllers\Settings\WorkspaceSettingsController`, `routes/settings.php`, `resources/js/settings.tsx` |
| Tests | `tests/Feature/Identity/WorkspaceBrandingTest.php`, `AgentSendSettingTest.php` |

## Branding

How the workspace presents itself to recipients: display name, logo, the From name and Reply-To
of its mail, and a support line. Presentation only; it never changes the seal or the mail's From
address ([docs/delivery/mail.md](../delivery/mail.md)).

## Agents may send envelopes

Whether an agent connected through the MCP endpoint ([docs/api/mcp-v1.md](../api/mcp-v1.md#sending))
may do what reaches a person by email: send an envelope, cancel one, and resend an invitation.

- **Off** (the default, for every workspace): an agent with `envelopes:write` prepares drafts
  from templates and a person reviews and sends them. The three tools are not offered to it, and
  a call is refused with `agent_send_disabled`.
- **On**: an agent whose credential holds `envelopes:write` may also send, cancel and resend.

It is saved as soon as it is changed (`PUT /workspaces/{workspace}/settings/agents` with
`{"agents_may_send": true|false}`) and applies from an agent's next request. It does not change
what an integration calling the REST API with a service credential may do: that is governed by
the credential's scopes alone ([service-credentials.md](service-credentials.md)). Signing is never
an agent's, whatever the setting: a recipient signs, as a person.

Every change is audited:

| Action | Actor | Payload |
|---|---|---|
| `identity.workspace_agent_send_changed` | the person who changed it | `workspace`, `from`, `to` |

Saving the value it already has records nothing.

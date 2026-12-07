# Workspace settings

What a workspace's owners and administrators change for the workspace as a whole, on its
**Settings** page, and the **Connected agents** page, where everyone sees the agents they have
connected to the workspace and owners and administrators see and end every one.

| | |
|---|---|
| Page | `/workspaces/{workspace}/settings` |
| Who can use it | the workspace's owners and administrators (the `update` workspace permission); anyone else is refused |
| Code | `App\Http\Controllers\Settings\WorkspaceSettingsController`, `routes/settings.php`, `resources/js/settings.tsx` |
| Tests | `tests/Feature/Identity/WorkspaceBrandingTest.php`, `AgentSendSettingTest.php`, `McpAccessSettingTest.php`; `tests/Feature/Integration/OAuth/ConnectedAgentsTest.php` |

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

## MCP access

Whether agents may reach the workspace's MCP endpoint at all
([docs/api/mcp-v1.md](../api/mcp-v1.md#switching-it-off)): the workspace's own kill switch, below
the operator's `ESIGN_MCP_ENABLED`.

- **On** (the default, for every workspace, existing and new): agents with a service credential
  holding `mcp:use`, or a person's OAuth connection, reach the endpoint as their scopes and role
  allow. It defaults on because both already need an operator-issued credential or a person's own
  consent.
- **Off**: the MCP endpoint answers every caller of this workspace `404 not_found`, as if it did
  not exist, whatever its credential or connection: no tool is listed and none runs. Nothing is
  revoked; turned back on, the same credentials and connections work again.

It is saved as soon as it is changed (`PUT /workspaces/{workspace}/settings/mcp` with
`{"mcp_enabled": true|false}`) and applies from an agent's next request. **The REST API is not
affected**: an integration calling it with a service credential, or a person's connection made for
the REST API, carries on. To stop one of those, revoke the credential or disconnect the
connection (below).

| Action | Actor | Payload |
|---|---|---|
| `identity.workspace_mcp_access_changed` | the person who changed it | `workspace`, `from`, `to` |

Saving the value it already has records nothing.

## Connected agents

| | |
|---|---|
| Page | `/workspaces/{workspace}/agents` (**Agents** in the workspace navigation; linked from Settings) |
| Who can use it | every member of the workspace; what they see and may do depends on their role (below) |
| Code | `App\Http\Controllers\Agents\ConnectedAgentsController`, `App\Domain\Identity\OAuth\AgentConnections`, `routes/agents.php`, `resources/js/agents.tsx` |

It shows the MCP endpoint's address and whether it is switched off (for the installation or the
workspace), then:

- **OAuth connections**: each person's agent connected to this workspace, one row per person and
  client: the client's name, the person and their role, whether it reaches the MCP endpoint or the
  REST API, its **scopes after the role ceiling** (what it may do now, not what it was granted),
  when it was connected and when it was last used. A connection is listed while it holds a token
  that can still call or refresh; one that has lapsed is not.
- **Service credentials with MCP access** (owners and administrators only): each usable
  credential holding `mcp:use`, with its label, prefix, scopes, last use and expiry.

| | Member (sender, auditor, …) | Owner, administrator |
|---|---|---|
| See their own connections | yes | yes |
| Disconnect their own connection | yes | yes |
| See and disconnect anyone's connection | no | yes |
| See and revoke the MCP credentials | no | yes |

**Disconnect** revokes every authorization code, access token and refresh token that person's
client holds for this workspace: the agent's next call is `401` and it cannot refresh. A token
request already under way when you disconnect is refused too, rather than issuing fresh tokens
just after. The client's registration stays, so connecting it again works and asks for consent again. The same
client's connection to the person's other workspaces is untouched.

**Revoke** ends the credential itself, everywhere and at once, the REST API included: a
credential's scopes are fixed when it is issued, so there is no taking `mcp:use` away from one on
its own. It cannot be restored; an operator issues a new one
([service-credentials.md](service-credentials.md)) with the scopes wanted.

The page is workspace-scoped on purpose: a connection or credential of another workspace is
`404`, as is the page for someone who is not a member. auth-laravel's own connected-clients pages
list a person's connections across every workspace and are not used here.

| Action | Actor | Payload |
|---|---|---|
| `identity.agent_connection_disconnected` | the person who disconnected it | `workspace`, `connection`, `user_id` (whose it was), `own`, `oauth_client` (`id`, `name`), `resource`, `access_tokens_revoked` |
| `identity.service_credential_revoked` | the person who revoked it | as for any revocation, with `reason` "Revoked on the Connected agents page." |

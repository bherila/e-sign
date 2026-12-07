# Workspace settings

What a workspace's owners and administrators change for the workspace as a whole, on its
**Settings** page, and the **Connected agents** page, where everyone sees the agents they have
connected to the workspace and owners and administrators see and end every one.

| | |
|---|---|
| Page | `/workspaces/{workspace}/settings` |
| Who can use it | the workspace's owners and administrators (the `update` workspace permission); anyone else is refused |
| Code | `App\Http\Controllers\Settings\WorkspaceSettingsController`, `routes/settings.php`, `resources/js/settings.tsx` |
| Tests | `tests/Feature/Identity/WorkspaceBrandingTest.php`, `AgentPermissionsTest.php`, `McpAccessSettingTest.php`; `tests/Feature/Integration/OAuth/AgentPermissionsEnforcementTest.php`, `tests/Feature/Integration/OAuth/ConnectedAgentsTest.php` |

## Branding

How the workspace presents itself to recipients: display name, logo, the From name and Reply-To
of its mail, and a support line. Presentation only; it never changes the seal or the mail's From
address ([docs/delivery/mail.md](../delivery/mail.md)).

## Agent permissions

Whether a person's agents may connect to the workspace, and whether they may do what reaches a
person by email: send an envelope, cancel one, and resend an invitation. These belong to each
membership, not to the workspace, and come in two layers:

- **Ceilings**, set for each member by the workspace's owners and administrators on the
  **Members** page (the **Agents** column): the most that member's agents may do. As with roles,
  only an owner changes an owner's ceilings (`403 owner_only` for an administrator).
- **Own choices**, set by each person for themselves on the **Connected agents** page (**My agent
  permissions**): each can be turned down, and back up to its ceiling, never above it.

What applies is the ceiling and the choice together: both on.

| | Ceiling default | Own choice default | What it allows |
|---|---|---|---|
| **Connect agents** | on | on | the person may approve an agent's OAuth connection to this workspace, and their agents' tokens keep working |
| **Agents may send** | off | on | the person's agents may send, cancel and resend invitations, over MCP and REST |

So by default everyone may connect an agent, and no one's agent may send until an owner or
administrator turns their send ceiling on. A new member starts with the defaults.

When **connect** stops applying, by either layer, every connection the person's agents hold in the
workspace ends at once: every authorization code, access token and refresh token their clients
hold for it is revoked, in the same transaction and under the lock on their membership row that
every token issue also takes, so a token request already under way is refused too. Consent is
refused while it is off (the workspace is shown but cannot be chosen), a code already issued
cannot be exchanged, a refresh token cannot be used, and any token that somehow survived is
answered `401`. Turning it back on revokes nothing and restores nothing: the person connects again
and consents again.

When **send** does not apply, the person's agents are not offered the MCP send tools
(`send_envelope`, `cancel_envelope`, `resend_invitation`; a call is refused with
`agent_send_disabled`), and over the REST API the matching endpoints answer
`403 agent_send_disabled` ([docs/api/native-v1.md](../api/native-v1.md#oauth-for-a-persons-agent)).
A caller missing `envelopes:write` is told `insufficient_scope` first. Drafts are unaffected: an
agent prepares them and the person sends them. Signing is never an agent's, whatever the
permission: a recipient signs, as a person.

| | Endpoint | Body | Who |
|---|---|---|---|
| Ceilings | `PUT /workspaces/{workspace}/members/{member}/agent-permissions` | `connect_ceiling`, `send_ceiling` (either or both, booleans) | owners and administrators; anyone else is `403` |
| Own choices | `PUT /workspaces/{workspace}/agents/permissions` | `may_connect`, `may_send` (either or both) | the person themselves; turning one on while its ceiling is off is `422 above_ceiling` |

Every change is audited, once, with the values before and after:

| Action | Actor | Payload |
|---|---|---|
| `identity.member_agent_permissions_changed` | the person who changed it | `workspace`, `member`, `user_id`, `own` (whether the person changed their own), `from` and `to` (each `connect_ceiling`, `connect_choice`, `send_ceiling`, `send_choice`), and, when connections were ended, `agent_connections_disconnected` and `access_tokens_revoked` |

Saving the values already there records nothing.

### Service credentials

A service credential is the workspace's own integration, not a person, so it has no membership.
Its REST access is what its scopes allow ([service-credentials.md](service-credentials.md)),
unchanged. Whether its **MCP** send tools are offered is a flag on the credential, `mcp_may_send`,
off for every new credential and set by owners and administrators on the **Connected agents**
page (the **May send** box in its row, `PUT /workspaces/{workspace}/agents/credentials/{credential}/send`
with `{"may_send": true|false}`). A rotated credential carries the flag over.

| Action | Actor | Payload |
|---|---|---|
| `identity.service_credential_mcp_send_changed` | the person who changed it | `workspace_id`, `credential_prefix`, `label`, `from`, `to` |

### From the workspace-wide setting

These replace the workspace's single **Agents may send envelopes** setting. The migration keeps
what it allowed: in a workspace where it was on, every member's send ceiling and every service
credential's `mcp_may_send` start on; elsewhere they start off. The old `workspaces.agents_may_send`
column is no longer read or written and is dropped in a later release.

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
  client: the client's name, the person and their role, its **access now**, when it was connected
  and when it was last used. A connection is listed while it holds a token that can still call or
  refresh; one that has lapsed is not.

  **Access now** is read from the connection's live tokens, not from the latest one issued. The
  same client can hold several grants at once, say a REST API grant that may write and, consented
  later, a narrower MCP grant that may only read; each stays usable until its tokens are revoked
  or expire. So the page lists every protected resource (**MCP endpoint**, **REST API**) that an
  unrevoked, unexpired access token or refresh token of the connection is bound to, and for each
  the scopes those tokens carry together, **after the role ceiling** (what they may do now, not
  what was granted). A refresh token counts with the scopes of the access token it was issued
  with, which is the most a renewal can ask for; `passport:purge` keeps that access token's row
  while the refresh token is live. Should the row be gone anyway, the grant is shown as the most
  that resource allows the person's role, marked "Not recorded". A grant drops off once its
  last token can neither call nor renew. Which grant was used or renewed last is activity, not
  authority: it changes nothing shown here.
- **Service credentials with MCP access** (owners and administrators only): each usable
  credential holding `mcp:use`, with its label, prefix, scopes, last use and expiry, and a **May
  send** box: whether its MCP send tools are offered ([Agent permissions](#service-credentials)).
- **My agent permissions**: the person's own choices, whether they may connect agents to this
  workspace and whether their agents may send ([Agent permissions](#agent-permissions)). A choice
  whose ceiling is off cannot be turned on and says so; turning connect off asks first, because it
  disconnects every agent the person has connected here.

| | Member (sender, auditor, …) | Owner, administrator |
|---|---|---|
| See their own connections | yes | yes |
| Disconnect their own connection | yes | yes |
| See and disconnect anyone's connection | no | yes |
| See and revoke the MCP credentials | no | yes |
| Set their own agent permissions, up to their ceilings | yes | yes |
| Set whether a credential's MCP send tools are offered | no | yes |

**Disconnect** revokes every authorization code, access token and refresh token that person's
client holds for this workspace, for every resource it reaches: its access to the REST API and
the MCP endpoint ends at once (its next call is `401`) and it cannot refresh. A token request
already under way when you disconnect is refused too, rather than issuing fresh tokens just
after. **Download links** the agent was already given are not credentials and are not ended: each
keeps working until it expires, at most 15 minutes after it was issued
([mcp-v1.md](../api/mcp-v1.md#download-links)). The confirmation says so. The client's registration stays, so connecting it again works and asks for consent again. The same
client's connection to the person's other workspaces is untouched.

**Revoke** ends the credential itself, everywhere and at once, the REST API included: a
credential's scopes are fixed when it is issued, so there is no taking `mcp:use` away from one on
its own. Download links already issued to it stay valid until they expire, as for a disconnect. It cannot be restored; an operator issues a new one
([service-credentials.md](service-credentials.md)) with the scopes wanted.

The page is workspace-scoped on purpose: a connection or credential of another workspace is
`404`, as is the page for someone who is not a member. auth-laravel's own connected-clients pages
list a person's connections across every workspace and are not used here.

| Action | Actor | Payload |
|---|---|---|
| `identity.agent_connection_disconnected` | the person who disconnected it | `workspace`, `connection`, `user_id` (whose it was), `own`, `oauth_client` (`id`, `name`), `resources` (every resource its live tokens reached), `resource` (the latest token's), `access_tokens_revoked` |
| `identity.service_credential_revoked` | the person who revoked it | as for any revocation, with `reason` "Revoked on the Connected agents page." |

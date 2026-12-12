# The MCP endpoint (`/api/v1/mcp`)

An [MCP](https://modelcontextprotocol.io) server over the native API, so an agent can read a
workspace's envelopes, templates and contracts, prepare drafts, and record contract changes,
either with the same service credential an integration uses or as a person, through OAuth, in one
of their workspaces. Every tool is one call of [the native API](native-v1.md), run in-process with
the caller's own credential; nothing here can see or do anything that REST call cannot.

Implements issues #240 (reads), #241 (writes), #242 (per-person OAuth) and #243 (the Connected
agents page, the switches, the limits and observability), the four parts of #239.

| | |
|---|---|
| Endpoint | `POST /api/v1/mcp`, Streamable HTTP, JSON responses, no session |
| Tool catalog | `app/Domain/Integration/Mcp/McpToolCatalog.php` (declared once; everything else is derived) |
| Server | `app/Domain/Integration/Mcp`, `app/Http/Controllers/Api/V1/McpController.php` |
| Libraries | [`mcp/sdk`](https://github.com/modelcontextprotocol/php-sdk) for the protocol, [`bherila/mcp-laravel-bridge`](https://github.com/bherila/mcp-laravel-bridge) for the operation registry, schemas, HTTP edge and in-process transport |
| Configuration | `esign.mcp` in `config/esign.php`; OAuth: `bherila-auth.oauth_server` in `config/bherila-auth.php` ([docs/operations/agent-oauth.md](../operations/agent-oauth.md)) |
| Console | **Connected agents** (`/workspaces/{workspace}/agents`) and the agent settings under **Settings** ([docs/operations/workspace-settings.md](../operations/workspace-settings.md)) |
| Tests | `tests/Feature/Integration/Mcp`, `tests/Feature/Integration/OAuth`, `tests/Feature/Identity/McpAccessSettingTest.php` |

---

## The rules

- **One workspace.** The credential, or the person's OAuth connection, belongs to exactly one
  workspace and every tool sees that workspace and no other. There is no workspace argument. An id from another workspace is
  `not_found`, exactly like an id that does not exist, as on REST.
- **The REST route decides.** A tool call is the REST request: authentication, the scope check,
  tenancy, validation, and the response are the route's. A tool's output schema *is* the REST
  response schema from [`resources/api/openapi-v1.json`](../../resources/api/openapi-v1.json),
  and every result is checked against it before it is sent.
- **A person decides what reaches people.** An agent can prepare drafts and record contract
  changes with the scopes for them. Sending, cancelling and resending an invitation email people,
  so an agent does them only when an owner or administrator allows it for that person or
  credential; otherwise `send_envelope` asks a person to approve the send, and cancelling and
  resending are not offered ([Sending](#sending)).
- **Nobody signs but a person.** No tool signs or accepts anything: a recipient signs, as a
  person, in the signing ceremony.
- **Retries do nothing twice.** Every write takes an `idempotency_key` ([Writing](#writing)).
- **No bytes.** Documents never pass through MCP. `get_envelope_download_links` returns
  short-lived signed links, and a PDF to import is PUT to a signed upload URL.

---

## Connecting

Two ways: [sign in with OAuth](#with-oauth-as-a-person) as yourself, which is what a chat client
does when you add the server by its URL alone, or [a service credential](#with-a-service-credential)
for an agent that runs unattended.

### With OAuth, as a person

#### Setting it up (operators, once)

The OAuth server is off until an operator turns it on; the full runbook, including the signing
keys for each deployment profile, is [docs/operations/agent-oauth.md](../operations/agent-oauth.md).
In short:

1. Provision the token signing keys (`passport:keys`, or the key variables in Docker): they are
   what turns the server on.
2. Rebuild the configuration cache (or restart the containers).
3. Check discovery from outside: `/.well-known/oauth-authorization-server` and
   `/.well-known/oauth-protected-resource/api/v1/mcp` both answer JSON naming `APP_URL`.
4. Leave `ESIGN_MCP_ENABLED` on (the default), and each workspace's **MCP access** on (also the
   default; [Switching it off](#switching-it-off)).

Nothing else is registered by hand: no client id, no secret, no redirect list. Each client
registers itself (RFC 7591) and proves possession with PKCE.

#### Connecting a client (everyone)

Where the deployment has turned the OAuth server on, a chat client connects with nothing but the
URL:

1. **Add the server by URL.** For example, in Claude Code:

   ```sh
   claude mcp add --transport http esign https://esign.example.com/api/v1/mcp
   ```

   or, in a client with a connector screen, add a custom connector with the URL
   `https://esign.example.com/api/v1/mcp` and no header.
2. **The client discovers the rest.** Its first request is answered `401` with
   `resource_metadata="https://esign.example.com/.well-known/oauth-protected-resource/api/v1/mcp"`.
   From there it reads the authorization server's metadata and registers itself at
   `/oauth/register`; you do nothing.
3. **Sign in and approve.** Your browser opens e-sign. Sign in as usual. The consent screen names
   the client, lists what it asks for, and asks **which workspace** it may act in: pick one of
   yours. Your role in each is shown beside it, because the connection can never do more than your
   role there allows.
4. **Use it.** The client receives its tokens and calls the tools. Ask it to run `whoami` to see the
   workspace, your role, and the scopes in effect.

What that connection may do:

- **Only the workspace you picked.** To use another workspace, connect again and pick it.
- **At most what your role allows**, checked on every call (the map is in
  [native-v1.md](native-v1.md#scopes-and-roles)). An `auditor` sees only read tools. If your role
  changes the next call follows it; if you are removed from the workspace, the connection's tokens
  are revoked.
- **Only while you may connect agents here.** Owners and administrators decide, for each member,
  whether their agents may connect, and you can turn it off for yourself
  ([agent permissions](../operations/workspace-settings.md#agent-permissions)). While it is off
  the workspace cannot be chosen on the consent screen, and turning it off ends every connection
  your agents hold there.
- **Sending waits for an owner or administrator**, who decides whether your agents may send; you
  can turn it off for yourself. Until then your agent asks, and you (or an owner or
  administrator) approve or decline each send in the app: see [Sending](#sending).
- **Its writes are yours.** The audit trail names you as the actor, with the client's id and name
  (`oauth_client`) and `via: "mcp"`.
- **Only this endpoint.** The token is issued for `/api/v1/mcp` and is refused by the REST API; a
  client that wants REST asks for `resource=<origin>/api/v1` instead
  ([native-v1.md](native-v1.md#oauth-for-a-persons-agent)).

Access tokens last 15 minutes and the client refreshes them by itself for up to 30 days of
inactivity. To disconnect, use **Disconnect** on the workspace's **Connected agents** page
([docs/operations/workspace-settings.md](../operations/workspace-settings.md#connected-agents)):
the client's tokens for that workspace are revoked at once, its next call is `401`, and it cannot
refresh. The end is permanent: a token request the client already had under way issues nothing
afterwards, and nothing from before the disconnect works again even after you connect the client
again, which starts afresh with a new consent. Being removed from the workspace, or having connect
turned off there, ends every connection of yours there the same way; rejoining or having it turned
back on revives none of them ([agent-oauth.md](../operations/agent-oauth.md#generations)).
Download links it was already given keep working until they expire, up to 15 minutes
([below](#download-links)). Owners and administrators can disconnect anyone's connection there. Removing the server
from the client alone leaves its tokens to expire. An operator can also refuse every OAuth token
at once by turning the OAuth server off.

#### Client walk-throughs

`<host>` is the deployment's host, as in `APP_URL`. Each needs the OAuth server on; with a
service credential instead, see [below](#with-a-service-credential).

**Claude (claude.ai and the desktop app): a custom connector.**

1. Settings, Connectors, **Add custom connector**.
2. Name it (for example `e-sign`) and set the URL to `https://<host>/api/v1/mcp`. Leave the OAuth
   client id and secret empty: the client registers itself.
3. **Connect.** A browser window opens on e-sign: sign in, pick the workspace, approve.
4. In a chat, enable the connector and ask "Which e-sign workspace am I connected to?"; it runs
   `whoami`.

On a Team or Enterprise plan an owner may need to add the connector for the organization first.

**Claude Code.**

```sh
claude mcp add --transport http esign https://<host>/api/v1/mcp
```

then `/mcp` in a session, choose `esign`, and **Authenticate**.

**Codex (CLI).** Verified against OpenAI's Codex MCP documentation at the time of writing, not
run against a deployment:

```sh
codex mcp add esign --url https://<host>/api/v1/mcp
codex mcp login esign
```

`codex mcp login` opens a browser for the sign-in and consent (`--no-browser` prints the URL
instead; paste the redirect URL back). No `--oauth-client-id` is needed: Codex registers itself.
The same server in `~/.codex/config.toml`:

```toml
[mcp_servers.esign]
url = "https://<host>/api/v1/mcp"
```

### With a service credential

#### 1. A credential

The endpoint needs a service credential holding **`mcp:use`**, and each tool needs the scope its
REST route needs. `mcp:use` is an admission ticket, like `compat:firma-v1`: it grants no data by
itself. A read-everything agent credential:

```sh
php artisan esign:credential:issue --workspace=<slug> --label="Agent (read-only)" \
  --scope=mcp:use --scope=envelopes:read --scope=templates:read --scope=contracts:read
```

An agent that also prepares drafts and keeps contracts up to date adds `envelopes:write` and
`contracts:write`. The secret is printed once
([docs/operations/service-credentials.md](../operations/service-credentials.md)). Grant only what
the agent needs: a credential without `contracts:read` never sees the contract tools.

#### 2. The client

Any MCP client that speaks Streamable HTTP and can send a header. For example, Claude Code:

```sh
claude mcp add --transport http esign https://esign.example.com/api/v1/mcp \
  --header "Authorization: Bearer esk_..."
```

or a client's JSON configuration:

```json
{
  "mcpServers": {
    "esign": {
      "type": "http",
      "url": "https://esign.example.com/api/v1/mcp",
      "headers": { "Authorization": "Bearer esk_..." }
    }
  }
}
```

A client that offers OAuth by itself does not need to: the header is used and no browser opens.

### What the client sees

`initialize` returns `serverInfo` (`name` `esign`, `title`, and `version`), the instructions,
and the names of the tools this connection may use. `serverInfo.version` is `1.0.0+` a
fingerprint of every tool definition, so it changes exactly when a release changes a tool; a
client that caches the tool list per version picks up the change. `tools/list` returns only the
tools whose scopes the connection holds (for OAuth, after the role ceiling), less the send tools
while the workspace does not let agents send.

---

## The transport

| Request | Answer |
|---|---|
| `POST` with one JSON-RPC message | `200` with the JSON-RPC response; `202` for a notification |
| `POST` with a JSON-RPC batch | `400`, JSON-RPC `-32600` |
| `GET` (open an SSE stream), `DELETE` (end a session) | `405`: there is no session and no stream |
| `OPTIONS` | The CORS preflight, answered for an allow-listed `Origin` only |

**Stateless.** `initialize` returns no `Mcp-Session-Id` and none is required: every request
stands alone, authenticated by its own `Authorization` header. A service credential is taken in
either form the REST API takes it, `Bearer esk_...` or the raw `esk_...`
([native-v1.md](native-v1.md)); prefer `Bearer`. Send `Mcp-Protocol-Version` after
`initialize`, as the specification asks.

**Origin.** A request with a browser `Origin` that is not in `ESIGN_MCP_ALLOWED_ORIGINS` is
refused with `403`, as the MCP specification requires of an HTTP server. The list is empty by
default, so only non-browser clients (which send no `Origin`) are served. The `Host` must be the
one in `APP_URL`; when `APP_URL` names a port, the same host without the port is accepted too,
because the production image's nginx passes PHP the host without it.

**Limits.** A request body over `esign.mcp.max_request_bytes` (256 KiB) is refused with `413`, before anything reads it: the check runs ahead of the framework's global middleware, which would otherwise decode and walk a JSON body first, and it measures the body itself when no `Content-Length` was sent.
Every response is `Cache-Control: no-store, private`.

---

## Errors

Two kinds, as the specification separates them.

**A tool that ran and failed** returns a result with `isError: true` whose text is the REST
error body, unchanged:

```json
{
  "content": [{ "type": "text", "text": "{\"error\":{\"code\":\"not_found\",\"message\":\"No envelope with that id exists in this workspace.\"}}" }],
  "isError": true
}
```

Act on `error.code`, exactly as an integration would: `not_found`, `insufficient_scope`,
`not_completed`, `unsupported`, `validation_failed`, `invalid_cursor`, `illegal_transition`,
`send_preconditions_failed`, `idempotency_key_reused`, `idempotency_key_in_flight`, and
`too_many_requests` for a call over a [limit](#limits). A tool the
credential lacks the scope for is not listed; called by name anyway, it answers
`insufficient_scope` with `details.required_scope`, as the REST route would. A send tool this
connection may not use (`cancel_envelope`, `resend_invitation`) answers `agent_send_disabled`
([Sending](#sending)); over REST, a person's connection gets the same code from the same two
operations.

**A request that is not a valid call** is a JSON-RPC error: an unknown tool name, or arguments
that do not match the tool's input schema (an extra property, an id that is not a ULID) are
`-32602`, with the failing JSON pointer in `error.data.validation_errors`.

**Before MCP is reached**, the endpoint answers like the REST API: `401 invalid_credential` with
no or a bad credential or token (with the `resource_metadata` challenge while OAuth is on), `403 insufficient_scope` (`details.required_scope: "mcp:use"`) for a
credential without `mcp:use`, and `404 not_found` when the endpoint is switched off, for the
whole installation or for the caller's workspace ([Switching it off](#switching-it-off)). A refused
`Origin` or `Host`, an oversized body and a batch are answered by the HTTP edge, in front of the
REST error boundary, with a plain `{"message": ...}` or a JSON-RPC error.

---

## Writing

Write tools are one `POST` or `PATCH` each, with the arguments as the JSON body (path ids
excepted) and the result the REST response, checked against its schema like any other.

**`idempotency_key`.** Every write takes one; `send_envelope` and `cancel_envelope` require it.
It is the REST `Idempotency-Key` header and uses the same store (`api_idempotency_keys`, kept 24
hours, per credential, or per person, workspace and client for OAuth). Use a new key for each new action and the same key, with the same
arguments, to retry one whose result you did not get: the retry returns the first result and does
nothing again. The same key with different arguments, on any tool, is `idempotency_key_reused`;
a retry while the first is still running is `idempotency_key_in_flight`. The body is sent with its
keys sorted, so the same arguments in another order are the same request.

**Drafts.** `create_draft_from_template` copies a published template version; `get_template`
lists each version's roles (`recipients`) and the fields only the sender can fill
(`sender_fields`). The draft comes back with `console_url`, where a person in the workspace
reviews it and sends it. `contract` sends the agreement against an existing contract (an
amendment, renewal, termination or notice of it) and needs `contracts:write` too; when the
envelope completes it lands on that contract, as on REST.

**Documents.** No PDF passes through MCP. `request_upload_url` returns a `document_id` and a
signed `upload_url`; the PDF is PUT there directly (raw bytes, no `Authorization`), and the
`document_id` is named once, within 24 hours, in `import_agreement` or as the letter of
`record_contract_notice`.

**Audit.** A write is recorded as the REST call records it, with the service credential as the
actor, or for an OAuth connection the person with `oauth_client` (the client's id and name), and
every audit row written while an MCP tool runs carries `via: "mcp"` in its payload.
Rows written by REST calls are unchanged.

---

## Sending

`send_envelope`, `cancel_envelope` and `resend_invitation` email people. This connection sends,
cancels and resends only while it may send and it holds `envelopes:write`; while it holds the
scope and may not send, `send_envelope` asks a person to approve the send instead
([Asking to send](#asking-to-send)). Whether it may send
([agent permissions](../operations/workspace-settings.md#agent-permissions)):

- **A person's OAuth connection**: when an owner or administrator has allowed that person's
  agents to send (their send ceiling, on the Members page) and the person has not turned it off
  for themselves (on the Connected agents page). The ceiling is off for every member until an
  owner or administrator turns it on.
- **A service credential**: when an owner or administrator has allowed that credential to send
  (its **May send** box on the Connected agents page). It is off for every new credential.
- Each change is audited, with the values before and after and who changed it
  (`identity.member_agent_permissions_changed`, `identity.service_credential_mcp_send_changed`).
- While it may not, `cancel_envelope` and `resend_invitation` are not in `tools/list` and a call
  by name is refused with `agent_send_disabled`. `send_envelope` stays listed and asks. Drafts,
  and every other write, are unaffected.
- `whoami` reports `agents_may_send`: true exactly when this connection sends, cancels and
  resends; and `agents_may_request_send`: true exactly when it holds `envelopes:write` and may not
  send, so `send_envelope` asks. At most one of them is true.
- It is read on every request; a client sees a change on its next call. There is no
  `notifications/tools/list_changed`, because the server keeps no session to send it on.
- A person's permission governs their agents everywhere: over the REST API, cancel and resend
  answer `403 agent_send_disabled` for their OAuth connection, and send asks exactly as here
  ([native-v1.md](native-v1.md#oauth-for-a-persons-agent)). A service credential's flag governs
  MCP only: calling the REST API it sends as its scopes allow, as it always has, because that is
  an integration a person wrote and configured.

### Asking to send

A connection that may not send calls `send_envelope` as usual. Nothing is sent: a **send
request** is recorded on the draft, and the result is the draft with `approval: "pending"`, its
`send_request` and its `console_url`
([workspace-settings.md](../operations/workspace-settings.md#send-requests)).

- **Who is told.** The person the agent acts for and the workspace's owners and administrators
  (for a service credential, the owners and administrators): one email each, and the request on
  the agreement's page and in the agreements list.
- **Who decides.** Any of them may decline, with an optional reason. Those who may send
  envelopes in the workspace may approve; the envelope is then sent as the person who approved,
  through the ordinary send, exactly as the draft stood when the agent asked.
- **What is approved is what was asked.** The request pins a digest of the draft (title,
  documents, recipients and their order and roles, values already filled in, contract, settings).
  Any edit to the draft cancels the request (`invalidated`, `draft_changed`); ask again after
  editing. A person sending or discarding the draft also settles it (`envelope_sent`,
  `envelope_closed`).
- **Expiry.** A request nobody decides lapses after `esign.agents.send_request_ttl_hours` (seven
  days by default).
- **Following it.** `get_envelope` returns `send_request` with `state` one of `pending`,
  `approved`, `declined` (with `decline_reason`), `expired` or `invalidated` (with
  `invalidated_reason`). A request past its time, or whose draft changed, reads as settled at
  once.
- **Asking again.** While a request is pending, `send_envelope` returns it rather than making a
  second; the same `idempotency_key` replays the first result. After it is settled, asking again
  makes a new one.

`resend_invitation` keeps the console's limits: only a recipient being waited on, and not within
`esign.signing.resend_cooldown_minutes` of their last invitation or reminder.

---

## Configuration

| Key | Env | Default | |
|---|---|---|---|
| `esign.mcp.enabled` | `ESIGN_MCP_ENABLED` | `true` | The kill switch. `false` makes `/api/v1/mcp` answer `404 not_found` like any address that does not exist. Read on every request, not when routes are cached; with a cached configuration, rebuild it after changing the variable. REST is unaffected. |
| `esign.mcp.allowed_origins` | `ESIGN_MCP_ALLOWED_ORIGINS` | empty | Comma-separated browser origins allowed to call the endpoint. |
| `esign.mcp.max_request_bytes` | `ESIGN_MCP_MAX_REQUEST_BYTES` | `262144` | The largest request body accepted; a larger one is `413`. |
| `esign.mcp.max_response_bytes` | `ESIGN_MCP_MAX_RESPONSE_BYTES` | `4194304` | The largest response sent; a larger one is replaced by a JSON-RPC `-32603` error. Lists are paged, so only a very large single envelope or contract comes near it. |
| `esign.mcp.limits.tool_calls_per_minute` | `ESIGN_MCP_TOOL_CALLS_PER_MINUTE` | `120` | `tools/call` per caller per minute ([Limits](#limits)). `0` turns the limit off. |
| `esign.mcp.limits.send_calls_per_hour` | `ESIGN_MCP_SEND_CALLS_PER_HOUR` | `30` | Calls of the tools that email people per caller per hour. `0` turns the limit off. |
| `esign.mcp.log_channel` | `ESIGN_MCP_LOG_CHANNEL` | empty | The log channel for the per-call line ([Observability](#observability)); empty is the default channel. |

The switch defaults on because nothing is reachable without `mcp:use`, which no credential
holds until an operator issues one. Turning it off is the way to stop every agent at once
without revoking each credential.

---

## Switching it off

Two switches, and both leave the REST API exactly as it was.

| | Who | Where | Scope |
|---|---|---|---|
| `ESIGN_MCP_ENABLED=false` | an operator | the environment | every workspace of the installation |
| **MCP access** off | a workspace's owners and administrators | Settings, Agents | that workspace |

Either way the endpoint answers `404 not_found`, the body any address that does not exist on
the API answers, to `initialize`, `tools/list` and `tools/call` alike: no tool is listed and none
runs. The instance switch is checked before authentication, so it says nothing about any caller.
The workspace switch is checked right after authentication, because only then is the workspace
known, and applies to every caller of that workspace: service credentials and OAuth connections,
whatever their scopes.

**MCP access** is **on** for every workspace, existing and new, until an owner or administrator
turns it off. It defaults on because the endpoint already needs an operator-issued credential
holding `mcp:use`, or a person's own consent; turning it off is the workspace's way to stop all
of its agents at once without revoking anything. Turned back on, the same credentials and
connections work again. Each change is audited as `identity.workspace_mcp_access_changed`, with
the value before and after and who changed it; it applies from the next request.

**REST is not affected, by design.** An integration calling the REST API with a service
credential, or a person's OAuth connection made for the REST API, carries on: those are governed
by their scopes and the person's role. To stop one of those, revoke the credential or disconnect
the connection on the Connected agents page.

---

## Limits

Every `tools/call` spends an allowance; `initialize`, `tools/list` and notifications do not.

| Allowance | Default | Window | Counts |
|---|---|---|---|
| Tool calls | 120 | a minute | every `tools/call` |
| Send tool calls | 30 | an hour | `send_envelope`, `cancel_envelope` and `resend_invitation`, on top of the first |

**Whose allowance.** A service credential has its own. An OAuth connection spends its
**person's**, shared by every client they have connected, so a second client buys a runaway
agent nothing; a credential's calls never spend a person's, nor the other way round. The send
allowance is stricter because a loop of those reaches people's inboxes, not tables.

**When a call is over either**, it is refused before it runs, as a tool error carrying the
REST API's 429 body, and the HTTP response carries `Retry-After` with the same number of seconds:

```json
{"error": {"code": "too_many_requests",
  "message": "This credential has made 120 tool calls in the last minute, the most allowed. Try again in 42 seconds.",
  "details": {"reason": "tool_call_limit", "limit": 120, "window_seconds": 60, "retry_after_seconds": 42}}}
```

`details.reason` is `tool_call_limit` or `send_tool_call_limit`. A refused call is not counted,
so waiting `retry_after_seconds` is always enough. Retry the same write with the same
`idempotency_key`.

**`whoami` reports them** as `limits`: whose allowance it is (`applies_to`: `credential` or
`person`), and for each allowance its `limit`, `window_seconds` and `remaining` (both null when
an operator has set the limit to `0`), with the send tools named.

The limits are the MCP endpoint's only. The REST API keeps its own stance: no overall request
limit, a ceiling on failed authentications, and `resend_invitation`'s cooldown, which applies
here too.

---

## Observability

Every `tools/call` writes one structured log line, `MCP tool call`, at `info`, to
`esign.mcp.log_channel` (the default channel when empty):

```json
{"tool": "send_envelope", "outcome": "tool_error", "error_code": "agent_send_disabled",
 "duration_ms": 4.2, "request_id": "01J…", "idempotency": null, "caller_kind": "oauth",
 "workspace_id": 7, "oauth_client_id": "…", "person_ref": "prs_…", "connection_id": "01J…",
 "token_ref": "tok_…"}
```

| Field | |
|---|---|
| `tool` | the tool's catalog name; `(unknown)` for a name the catalog does not have |
| `outcome` | `ok`, `tool_error` (the REST error's code in `error_code`, including `insufficient_scope`, `agent_send_disabled` and `too_many_requests`), `protocol_error` (a JSON-RPC error, its number in `error_code`), or `exception` |
| `duration_ms` | from the call reaching the server to its result, refusals included |
| `request_id` | the HTTP request's id, also in the response's `X-Request-Id`. Generated by the server; an `X-Request-Id` the client sends is ignored |
| `idempotency` | for a write tool, what the REST request's idempotency layer did: `none` (no `idempotency_key`), `first`, `replayed` or `refused` ([native-v1.md](native-v1.md#observability)). Null for a read, and for a write refused before it ran (scope, a limit, `agent_send_disabled`) |
| `caller_kind` | `service_credential` (with `credential_prefix`, the public `esk_…` prefix) or `oauth` (with `oauth_client_id`, `person_ref`, `connection_id` and `token_ref`) |
| `workspace_id` | the workspace's internal id |
| `person_ref` | OAuth only: the person, as an opaque keyed reference (`prs_…`, an HMAC of their user id under a key derived from `APP_KEY`), never a name or an email address |
| `connection_id` | OAuth only: the public id of the connection (person, client, workspace) that the Connected agents page and the disconnect audit event name; the same across every refresh, disconnect and fresh consent. It names the connection, not a refresh-token family: each consent starts a new family ([agent-oauth.md](../operations/agent-oauth.md#generations)) |
| `token_ref` | OAuth only: the access token used, as an opaque keyed reference to its id (`tok_…`); it changes on every refresh |

A tool runs its REST operation in-process, and for an OAuth caller that request writes its own
`API agent request` line ([native-v1.md](native-v1.md#observability)) with `via: mcp`, the same
`request_id`, `person_ref`, `connection_id` and `token_ref`, and the REST status. Join the two on
`request_id`.

**Never logged:** the call's arguments (the idempotency key among them), its result, error
messages (which may quote the input), the token, and anyone's name or email address. The line is
built from identifiers only, and `tests/Feature/Integration/Mcp/McpObservabilityTest.php` puts a
marker in every argument and in the person's name and email and checks that nothing logged during
the call contains it, the access token, the refresh token or the token's id. There is no metrics
facility in this application: the line is the metric, every field a flat scalar a log pipeline can
count and aggregate on (calls per tool, error rate per code, latency percentiles, calls per
workspace, client or connection).

---

## What agents can never do

Whatever a credential's scopes, a person's role or a workspace's settings, no MCP tool can:

- **Sign, accept or decline.** A recipient signs, as a person, in the signing ceremony.
- **See or touch another workspace.** There is no workspace argument; a foreign id is
  `not_found`.
- **Exceed the person's role.** An OAuth connection's scopes are cut down to the role on every
  call; an `auditor` connection only reads.
- **Send, cancel or resend unless an owner or administrator has allowed it** for that person or
  credential ([Sending](#sending)). Without it, an agent can only ask, and a person sends.
- **Move document bytes through MCP**, or read a stored file directly: downloads are short-lived
  signed links, uploads go to a signed URL.
- **Manage people or access**: members, roles, credentials, OAuth connections, webhook endpoints,
  workspace settings (including the switches and the agent permissions above), and template editing
  stay in the console, done by people.
- **Upload a new PDF for signature**: drafts start from published templates.
- **Skip the audit trail.** Every write is recorded with `via: "mcp"`, as the credential or as the
  person with the client.
- **Outrun the limits**, or switch them, or the endpoint, off or on.

---

## Staging walk-through

Before a release that changes the MCP endpoint, run this on staging with synthetic data and
controlled recipients. Record the commit, deployment profile, client and version, date and
outcome for each step privately. The CI scenario on both profiles exercises the protocol,
declines a request, enables sending, sends and disconnects (`scripts/e2e/drive.py oauth`).
The actual clients and human approval checks below still need a staging run.

1. **Discovery.** `curl -fsS https://<host>/.well-known/oauth-protected-resource/api/v1/mcp`
   names `https://<host>/api/v1/mcp`; an unauthenticated `POST /api/v1/mcp` is `401` with
   `resource_metadata`.
2. **Connect** with a Claude custom connector and with `codex mcp add` / `codex mcp login`
   ([walk-throughs](#client-walk-throughs)) as a synthetic `sender`. The consent screen lists the
   person's workspaces with their roles.
3. **Read.** Ask the agent for `whoami` (workspace, role, scopes after the ceiling, `limits`),
   then to list contracts and templates.
4. **Prepare a draft** from a published template. It appears in Agreements as a draft, with
   `console_url` opening it.
5. **Sending is off.** With the sender's send ceiling off, check that `send_envelope`
   returns `approval: pending` and the agreement shows what the person would approve.
   Check the sender, owners and administrators each get one notification.
   Decline it with a reason and check `get_envelope` for the reason. Ask again, edit
   the draft and check for `invalidated` with `draft_changed`. Request the revised send,
   approve it and verify the invitation arrives. Use a fresh `idempotency_key` for each
   new request and the same key only when retrying that request.
6. **Allow agent sends.** As owner, enable the sender's **Agents may send** ceiling under
   Members. Check the sender's own choice on Connected agents and verify `whoami`
   reports `agents_may_send`. Prepare a **second draft** and send it directly through
   the agent. Verify the invitation arrives. The first draft was already sent by its approver.
7. **Audit.** Confirm the approved send is attributed to the human approver, draft creation
   and the direct agent send to the sender with `oauth_client` and `via: "mcp"`, and the
   ceiling change to the owner.
8. **Connected agents.** As the sender, the page lists only their own connection with the scopes
   of each grant it holds and its last use; as an owner, everyone's and the credentials holding
   `mcp:use`.
9. **Disconnect** the connection there. The agent's next call fails with `401`, and it cannot
   refresh: it asks to sign in again. A download link it fetched before still works until it
   expires. The audit log shows `identity.agent_connection_disconnected`.
10. **MCP access off** (Settings, as an owner): reconnect the agent and see every call fail with
    `404`, while a REST call with a service credential still works. Turn it back on.
11. **Limits.** With `ESIGN_MCP_SEND_CALLS_PER_HOUR=1` on staging, a second send is refused with
    `too_many_requests` and `Retry-After`. Restore the setting.
12. **Logs.** The `MCP tool call` lines for the session carry tool names, outcomes and ids, and no
    titles, names or email addresses.

Restore the original workspace settings and member choices, then remove the test connections.
Keep invitation and download links, tokens and callback parameters out of the evidence record.

---

## Download links

`get_envelope_download_links` calls `GET /api/v1/envelopes/{envelope}/download-links`, a REST
endpoint added for it ([native-v1.md](native-v1.md#download-links)). Each link:

- names one file of one completed envelope: the executed PDF, each sealed document of a set,
  the completion report, the evidence JSON, or the evidence bundle zip;
- works with no credential, and expires fifteen minutes after it was issued; the expiry is
  inside the signature;
- streams through this application like every other download. Nothing is presigned and no
  storage path appears in it.

A link outlives the credential it was issued to by at most those fifteen minutes. Treat a link
like the file: the instructions tell the agent to give it only to the person who asked.

---

## Tool catalog

Generated from the tool definitions by `App\Domain\Integration\Mcp\McpCatalogDocument` and
checked by `tests/Feature/Integration/Mcp/McpCatalogDocumentTest.php`, as the OpenAPI document
is checked against the router. To update it after changing a tool:

```sh
UPDATE_MCP_CATALOG=1 php artisan test --filter=McpCatalogDocumentTest
```

Reads are `readOnlyHint: true`. A write says whether it is destructive and whether it reaches
people (`openWorldHint`); only the send tools do. `idempotentHint` is true where a repeat with
the same arguments does nothing more even without a key. The full input and output JSON Schemas
are what `tools/list` returns.

<!-- mcp-tool-catalog:start (generated; edit app/Domain/Integration/Mcp/McpToolCatalog.php, then run the test with UPDATE_MCP_CATALOG=1) -->

| Tool | Scope | Kind | Calls |
|---|---|---|---|
| [`whoami`](#whoami) | `mcp:use` | read | `GET /api/v1/me` |
| [`list_envelopes`](#list_envelopes) | `envelopes:read` | read | `GET /api/v1/envelopes` |
| [`get_envelope`](#get_envelope) | `envelopes:read` | read | `GET /api/v1/envelopes/{envelope}`<br>`GET /api/v1/envelopes/{envelope}/values` |
| [`get_envelope_events`](#get_envelope_events) | `envelopes:read` | read | `GET /api/v1/envelopes/{envelope}/events` |
| [`get_envelope_download_links`](#get_envelope_download_links) | `envelopes:read` | read | `GET /api/v1/envelopes/{envelope}/download-links` |
| [`list_templates`](#list_templates) | `templates:read` | read | `GET /api/v1/templates` |
| [`get_template`](#get_template) | `templates:read` | read | `GET /api/v1/templates/{template}` |
| [`list_contracts`](#list_contracts) | `contracts:read` | read | `GET /api/v1/contracts` |
| [`get_contract`](#get_contract) | `contracts:read` | read | `GET /api/v1/contracts/{contract}` |
| [`get_contract_history`](#get_contract_history) | `contracts:read` | read | `GET /api/v1/contracts/{contract}/history` |
| [`create_draft_from_template`](#create_draft_from_template) | `envelopes:write` | write | `POST /api/v1/envelopes` |
| [`update_draft`](#update_draft) | `envelopes:write` | write | `PATCH /api/v1/envelopes/{envelope}` |
| [`send_envelope`](#send_envelope) | `envelopes:write` | write, **send** | `POST /api/v1/envelopes/{envelope}/send` |
| [`cancel_envelope`](#cancel_envelope) | `envelopes:write` | write, **send** | `POST /api/v1/envelopes/{envelope}/cancel` |
| [`resend_invitation`](#resend_invitation) | `envelopes:write` | write, **send** | `POST /api/v1/envelopes/{envelope}/recipients/{recipient}/resend` |
| [`set_contract_terms`](#set_contract_terms) | `contracts:write` | write | `POST /api/v1/contracts/{contract}/instruments/{instrument}/terms` |
| [`record_contract_notice`](#record_contract_notice) | `contracts:write` | write | `POST /api/v1/contracts/{contract}/notices` |
| [`request_upload_url`](#request_upload_url) | `contracts:write` | write | `POST /api/v1/contracts/import/uploads` |
| [`import_agreement`](#import_agreement) | `contracts:write` | write | `POST /api/v1/contracts/import` |

### whoami

**Who am I.** Scope `mcp:use`. REST operation `getPrincipal`.

Describe the credential this connection uses: the one workspace it belongs to (every other tool sees that workspace and no other), its label and expiry, the scopes it holds, `agents_may_send`, whether this connection may send envelopes, cancel them and resend invitations, and `agents_may_request_send`, whether send_envelope instead asks a person to approve the send. `limits` says how many tool calls this connection may make and how many are left. Call it first to learn which workspace you are in and which tools your scopes allow.

No arguments: send `{}`.

Returns the JSON of `GET /api/v1/me` (OpenAPI `getPrincipal`), with `agents_may_send` (Whether this connection sends, cancels and resends: it may send and it holds `envelopes:write`) and `agents_may_request_send` (Whether send_envelope asks a person to approve the send: it holds `envelopes:write` and may not send) and `limits` (How many tool calls this connection may make, and how many are left).

### list_envelopes

**List envelopes.** Scope `envelopes:read`. REST operation `listEnvelopes`.

List the workspace's envelopes (agreements sent, or being prepared, for signature), newest first, as summaries. Every filter is optional and they combine with AND. Results come a page at a time: when `meta.next_cursor` is a string there are more, so call again with it as `cursor` and the same filters; null means this was the last page. Use get_envelope for one envelope in full.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `state` | list of `draft`, `sent`, `in_progress`, `finalizing`, `completed`, `cancelled`, `declined`, `expired`, `finalization_failed` | no | Only envelopes in one of these states. `draft` is being prepared and has not been sent; `sent` and `in_progress` are out for signature (in_progress once someone has acted); `finalizing` is signed and being sealed; `completed` is fully signed and sealed; `cancelled`, `declined`, `expired` and `finalization_failed` ended without completing. |
| `q` | string | no | Text to find in the title or in a recipient's name or email address, as a case-insensitive substring. |
| `created_from` | string | no | Only envelopes created at or after this time. A date (YYYY-MM-DD, meaning midnight UTC) or an RFC 3339 date-time with its offset, such as 2026-12-01T09:30:00Z. Ranges are half-open: `_from` is inclusive and `_before` is exclusive. |
| `created_before` | string | no | Only envelopes created before this time. A date (YYYY-MM-DD, meaning midnight UTC) or an RFC 3339 date-time with its offset, such as 2026-12-01T09:30:00Z. Ranges are half-open: `_from` is inclusive and `_before` is exclusive. |
| `completed_from` | string | no | Only envelopes that completed at or after this time. Leaves out every envelope that has not completed. A date (YYYY-MM-DD, meaning midnight UTC) or an RFC 3339 date-time with its offset, such as 2026-12-01T09:30:00Z. Ranges are half-open: `_from` is inclusive and `_before` is exclusive. |
| `completed_before` | string | no | Only envelopes that completed before this time. Leaves out every envelope that has not completed. A date (YYYY-MM-DD, meaning midnight UTC) or an RFC 3339 date-time with its offset, such as 2026-12-01T09:30:00Z. Ranges are half-open: `_from` is inclusive and `_before` is exclusive. |
| `recipient_email` | string | no | Only envelopes with a recipient at exactly this email address (case-insensitive). Use `q` for part of an address. |
| `cursor` | string | no | Omit for the first page. To get the next one, pass `meta.next_cursor` from the previous result unchanged, with the same filters. A value this API did not issue is `invalid_cursor`. |
| `limit` | integer, 1 to 100 | no | How many to return in this page, 1 to 100. Defaults to 25. |

Returns the JSON of `GET /api/v1/envelopes` (OpenAPI `listEnvelopes`), unchanged.

### get_envelope

**Get an envelope.** Scope `envelopes:read`. REST operation `getEnvelope`.

One envelope in full: its state and dates, its documents, each recipient in signing order with their own state and when they were invited, reminded, signed or declined, and the delivery of their latest invitation or reminder (`delivery`: whether it was delivered, bounced or reported as spam, and whether a person needs to act on it), the contract it belongs to (`contract`), and `values`: every field with what has been filled in so far. Signature images are not included.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `envelope` | ULID | yes | The envelope's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |

Returns the JSON of `GET /api/v1/envelopes/{envelope}` (OpenAPI `getEnvelope`), with `values`, the `data` of `GET /api/v1/envelopes/{envelope}/values`.

### get_envelope_events

**Get an envelope's events.** Scope `envelopes:read`. REST operation `listEnvelopeEvents`.

The timeline of one envelope, oldest first: sent, viewed, signed, declined, reminded, completed and the rest, each with when it happened and what it concerned. Paged like list_envelopes: pass `meta.next_cursor` back as `cursor` while it is a string.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `envelope` | ULID | yes | The envelope's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |
| `cursor` | string | no | Omit for the first page. To get the next one, pass `meta.next_cursor` from the previous result unchanged, with the same filters. A value this API did not issue is `invalid_cursor`. |
| `limit` | integer, 1 to 100 | no | How many to return in this page, 1 to 100. Defaults to 25. |

Returns the JSON of `GET /api/v1/envelopes/{envelope}/events` (OpenAPI `listEnvelopeEvents`), unchanged.

### get_envelope_download_links

**Get download links for a completed envelope.** Scope `envelopes:read`. REST operation `getEnvelopeDownloadLinks`.

Short-lived links (valid for 15 minutes, until `expires_at`) to a completed envelope's files: the executed PDF, sealed by the service, the completion report, the machine-readable evidence, and the whole evidence bundle as a zip. Anyone holding a link can download that one file until it expires, so give it only to the person who asked. An envelope that has not completed is `not_completed`; ask again after it completes.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `envelope` | ULID | yes | The envelope's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |

Returns the JSON of `GET /api/v1/envelopes/{envelope}/download-links` (OpenAPI `getEnvelopeDownloadLinks`), unchanged.

### list_templates

**List templates.** Scope `templates:read`. REST operation `listTemplates`.

List the workspace's templates (reusable agreements with their signing fields placed), each with its current published version. Paged like list_envelopes. Use get_template for every published version, its recipient roles, and which fields become contract terms.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `cursor` | string | no | Omit for the first page. To get the next one, pass `meta.next_cursor` from the previous result unchanged, with the same filters. A value this API did not issue is `invalid_cursor`. |
| `limit` | integer, 1 to 100 | no | How many to return in this page, 1 to 100. Defaults to 25. |

Returns the JSON of `GET /api/v1/templates` (OpenAPI `listTemplates`), unchanged.

### get_template

**Get a template.** Scope `templates:read`. REST operation `getTemplate`.

One template with every published version, oldest first. Each version lists the recipient roles to address (`recipients`), the document it copies, and `term_roles`: which field's value becomes which contract term when an envelope sent from it completes.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `template` | ULID | yes | The template's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |

Returns the JSON of `GET /api/v1/templates/{template}` (OpenAPI `getTemplate`), unchanged.

### list_contracts

**List contracts.** Scope `contracts:read`. REST operation `listContracts`.

List the workspace's contracts, newest first. A contract is the agreement as it stands over time: the envelope that created it or an imported document, and every amendment, renewal and notice since. Each has its status, counterparties, effective date, current term end, notice deadline and end date. Every filter is optional. Paged like list_envelopes. Use get_contract for its instruments and terms.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `status` | list of `pending`, `active`, `expiring`, `expired`, `terminated`, `no_documents`, `superseded` | no | Only contracts with one of these statuses. `pending` has not taken effect yet; `active` is in force; `expiring` is in force and ends or reaches its notice deadline soon; `expired` reached its end; `terminated` was ended by notice; `no_documents` holds no document, every one having been moved to another contract. `superseded` is reserved and matches nothing yet. |
| `reference` | string | no | The workspace's own reference for the contract, matched exactly. |
| `counterparty` | string | no | Text to find in a counterparty's name or email address, as a case-insensitive substring. |
| `expiring_before` | date | no | A date, YYYY-MM-DD, inclusive: contracts that have not ended and either end on or before it, or have a notice deadline between today and it. Use it to find renewals and notice deadlines coming up. |
| `cursor` | string | no | Omit for the first page. To get the next one, pass `meta.next_cursor` from the previous result unchanged, with the same filters. A value this API did not issue is `invalid_cursor`. |
| `limit` | integer, 1 to 100 | no | How many to return in this page, 1 to 100. Defaults to 25. |

Returns the JSON of `GET /api/v1/contracts` (OpenAPI `listContracts`), unchanged.

### get_contract

**Get a contract.** Scope `contracts:read`. REST operation `getContract`.

One contract in full: its status and upcoming dates (effective date, current term end, notice deadline, end), its instruments in order (the original agreement, amendments, renewals, notices), its effective terms with the instrument and field each came from (`terms`), and every term ever recorded (`term_history`).

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `contract` | ULID | yes | The contract's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |

Returns the JSON of `GET /api/v1/contracts/{contract}` (OpenAPI `getContract`), unchanged.

### get_contract_history

**Get a contract's history.** Scope `contracts:read`. REST operation `getContractHistory`.

Every change to one contract, oldest first: instruments added or moved, terms recorded, notices given, status changes, each with when it happened and who did it. Paged like list_envelopes.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `contract` | ULID | yes | The contract's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |
| `cursor` | string | no | Omit for the first page. To get the next one, pass `meta.next_cursor` from the previous result unchanged, with the same filters. A value this API did not issue is `invalid_cursor`. |
| `limit` | integer, 1 to 100 | no | How many to return in this page, 1 to 100. Defaults to 25. |

Returns the JSON of `GET /api/v1/contracts/{contract}/history` (OpenAPI `getContractHistory`), unchanged.

### create_draft_from_template

**Create a draft from a template.** Scope `envelopes:write`. REST operation `createEnvelope`.

Prepare a draft envelope from a published template version: who signs in each role, the values the sender fills in, and a title. Nothing is sent and nobody is emailed. The result is the draft, with `console_url`, where a person in the workspace reviews it and sends it. Get the version id, its roles (`recipients[].id`) and the fields you may fill (`sender_fields`) from get_template. To send the agreement against an existing contract (an amendment, renewal, termination or notice of it) rather than start a new contract when it completes, give `contract`, which needs `contracts:write` too.

Write: not destructive; changes only this workspace's records; retried safely with the same `idempotency_key`.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `template_version_id` | ULID | yes | A published template version's id, from get_template (`versions[].id`) or list_templates. The draft copies that version's document, fields and roles. |
| `title` | string | no | Defaults to the template's name. Recipients see it in their invitation. |
| `recipients` | list of object | no | The person in each role: one entry per role, with their name and email address. A role left out keeps what the template or the draft already has. |
| `values` | object | no | Values the sender fills in, keyed by field id: text as a string, a checkbox as true or false, a date as YYYY-MM-DD. get_template lists under `sender_fields` the fields only the sender can fill; sending refuses a `required` one left empty. Signatures, initials and dates signed are never the sender's to fill. |
| `contract` | object | no | Send the envelope against an existing contract in the workspace. Requires `contracts:write` as well as `envelopes:write`. Set, changed or cleared only while the envelope is a draft. |
| `expires_in_hours` | integer, 1 to 87600 or null | no | How long the envelope stays open for signing once sent, in hours. Omit for seven days; null for an envelope that never expires. |
| `idempotency_key` | string | no | Optional; recommended. A key of your choosing, new for each new action, such as a UUID. Retrying with the same key and the same arguments returns the first result and does nothing again; the same key with different arguments is `idempotency_key_reused`. A key is remembered for 24 hours. |

Returns the JSON of `POST /api/v1/envelopes` (OpenAPI `createEnvelope`), unchanged.

### update_draft

**Update a draft.** Scope `envelopes:write`. REST operation `updateEnvelope`.

Change a draft envelope before it is sent: its title, who signs in each role (name and email), the values the sender fills in, and the contract it is sent against. Only what you pass changes. An envelope that has been sent cannot be changed (`illegal_transition`); cancel it and prepare a new draft instead.

Write: not destructive; changes only this workspace's records; retried safely with the same `idempotency_key`.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `envelope` | ULID | yes | The envelope's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |
| `title` | string | no | The new title. Recipients see it in their invitation. |
| `recipients` | list of object | no | The person in each role: one entry per role, with their name and email address. A role left out keeps what the template or the draft already has. |
| `values` | object | no | Values the sender fills in, keyed by field id: text as a string, a checkbox as true or false, a date as YYYY-MM-DD. get_template lists under `sender_fields` the fields only the sender can fill; sending refuses a `required` one left empty. Signatures, initials and dates signed are never the sender's to fill. |
| `contract` | object or null | no | An object sets or replaces the contract the draft is sent against; null clears it; leave it out to keep it. Needs `contracts:write`. |
| `idempotency_key` | string | no | Optional; recommended. A key of your choosing, new for each new action, such as a UUID. Retrying with the same key and the same arguments returns the first result and does nothing again; the same key with different arguments is `idempotency_key_reused`. A key is remembered for 24 hours. |

Returns the JSON of `PATCH /api/v1/envelopes/{envelope}` (OpenAPI `updateEnvelope`), unchanged.

### send_envelope

**Send an envelope.** Scope `envelopes:write`. REST operation `sendEnvelope`.

Send a draft for signature: the first recipients in signing order are emailed an invitation at once, and the rest as their turn comes. This reaches people and cannot be taken back, only cancelled; send only what the person asked you to send. Every problem that stops it (a missing email, a required value not filled) comes back at once under `details.problems`. The result is the sent envelope: who it went to, in which order, and each recipient's state. When this connection may not send (whoami's `agents_may_request_send`), nothing is sent: the call asks a person to approve the send, and the result is the draft with `approval: pending`, its `send_request` and its `console_url`. A person approves it in the app (the envelope is then sent as them, exactly as the draft stood when you asked) or declines it, with a reason you can read; any edit to the draft first cancels the request. Follow `send_request.state` with get_envelope: `pending`, `approved`, `declined`, `expired` or `invalidated`. Asking again while a request is pending returns that request. Requires `idempotency_key`: retrying with the same key returns the first result and never sends or asks twice.

Write: destructive; reaches people outside the workspace; retried safely with the same `idempotency_key`. **Send**: sends while this connection may send; otherwise it asks a person to approve the send and answers `approval: pending` (see "Sending").

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `envelope` | ULID | yes | The envelope's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |
| `idempotency_key` | string | yes | Required. A key of your choosing, new for each new action, such as a UUID. Retrying with the same key and the same arguments returns the first result and does nothing again; the same key with different arguments is `idempotency_key_reused`. A key is remembered for 24 hours. |

Returns the JSON of `POST /api/v1/envelopes/{envelope}/send` (OpenAPI `sendEnvelope`), unchanged.

### cancel_envelope

**Cancel an envelope.** Scope `envelopes:write`. REST operation `cancelEnvelope`.

Withdraw an envelope that is a draft or out for signature. Recipients who were invited are told it was cancelled, with the reason, and their signing links stop working. A completed envelope cannot be cancelled (`illegal_transition`). Requires a reason and `idempotency_key`.

Write: destructive; reaches people outside the workspace; retried safely with the same `idempotency_key`. **Send**: offered only while this connection may send (see "Sending"); otherwise not listed, and a call is refused with `agent_send_disabled`.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `envelope` | ULID | yes | The envelope's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |
| `reason` | string | yes | Why it is cancelled. Recipients who were invited read it, and it is kept on the envelope and in its history. At most 500 characters. |
| `idempotency_key` | string | yes | Required. A key of your choosing, new for each new action, such as a UUID. Retrying with the same key and the same arguments returns the first result and does nothing again; the same key with different arguments is `idempotency_key_reused`. A key is remembered for 24 hours. |

Returns the JSON of `POST /api/v1/envelopes/{envelope}/cancel` (OpenAPI `cancelEnvelope`), unchanged.

### resend_invitation

**Resend an invitation.** Scope `envelopes:write`. REST operation `resendEnvelopeInvitation`.

Email one recipient a fresh signing link, for an envelope out for signature whose turn it is: a link that was lost or went to spam. The link sent before stops working. Refused within a few minutes of the last invitation or reminder to them (`too_many_requests`, with `details.retry_after_seconds`), and for a recipient who is not being waited on (`conflict`). Take the recipient id from get_envelope (`recipients[].id`).

Write: destructive; reaches people outside the workspace; retried safely with the same `idempotency_key`. **Send**: offered only while this connection may send (see "Sending"); otherwise not listed, and a call is refused with `agent_send_disabled`.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `envelope` | ULID | yes | The envelope's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |
| `recipient` | ULID | yes | The recipient's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |
| `idempotency_key` | string | no | Optional; recommended. A key of your choosing, new for each new action, such as a UUID. Retrying with the same key and the same arguments returns the first result and does nothing again; the same key with different arguments is `idempotency_key_reused`. A key is remembered for 24 hours. |

Returns the JSON of `POST /api/v1/envelopes/{envelope}/recipients/{recipient}/resend` (OpenAPI `resendEnvelopeInvitation`), unchanged.

### set_contract_terms

**Set a contract's terms.** Scope `contracts:write`. REST operation `setContractTerms`.

Record terms on one instrument of a contract (its original, an amendment, a renewal): the effective date, term end, auto-renewal, renewal term, notice period, or termination date. A term left out is left alone; null is a value. Earlier instruments' terms stay in the history, and the contract's status and dates are worked out again. A note saying why is required. Take the instrument id from get_contract (`instruments[].id`).

Write: not destructive; changes only this workspace's records; retried safely with the same `idempotency_key`.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `contract` | ULID | yes | The contract's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |
| `instrument` | ULID | yes | The instrument's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |
| `terms` | object | yes | The fields to set on this instrument, each a value or `null`. A field left out is left alone; `null` is a value (`term_end: null` means no fixed end) and overrides earlier instruments. Dates are `YYYY-MM-DD`. `termination_effective_date` only on a `termination` instrument. Checked as a whole: the term cannot end before it takes effect, a termination cannot take effect before the contract does, and `auto_renew: true` needs a `renewal_term_months` and a `term_end`. |
| `note` | string | yes | Why, for example where in the document the term is found. Kept with every entry and in the audit trail. |
| `idempotency_key` | string | no | Optional; recommended. A key of your choosing, new for each new action, such as a UUID. Retrying with the same key and the same arguments returns the first result and does nothing again; the same key with different arguments is `idempotency_key_reused`. A key is remembered for 24 hours. |

Returns the JSON of `POST /api/v1/contracts/{contract}/instruments/{instrument}/terms` (OpenAPI `setContractTerms`), unchanged.

### record_contract_notice

**Record a contract notice.** Scope `contracts:write`. REST operation `recordContractNotice`.

Record a notice that was given outside this service: a termination, a notice of non-renewal, or another notice. It is added to the contract's history as "Recorded, not signed" on the day it was given; a termination ends the contract on its effective date, and a non-renewal notice stops it renewing. To keep the letter with it, upload it first with request_upload_url and pass its `document_id`.

Write: not destructive; changes only this workspace's records; retried safely with the same `idempotency_key`.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `contract` | ULID | yes | The contract's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |
| `kind` | `termination`, `non_renewal_notice`, `notice` | yes | `termination` ends the contract on `effective_date`; `non_renewal_notice` stops it renewing at the end of the term that date falls in; `notice` is any other notice, kept in the history and changing no term. |
| `effective_date` | date | yes | `YYYY-MM-DD`: the day the notice takes effect. For a `termination`, recorded as the contract's `termination_effective_date` term, so the contract ends that day; for a `non_renewal_notice`, the contract stops renewing at the end of the term it falls in. |
| `given_date` | date or null | no | `YYYY-MM-DD`: the day the notice was given, which places it in the history. Defaults to today in the contracts timezone. |
| `reason` | string | yes | Why the notice was given. Kept on the instrument as `note` and shown in the history. |
| `document_id` | ULID | no | The letter, a PDF uploaded through request_upload_url. Optional. The `document_id` request_upload_url returned, after the PDF was PUT to its `upload_url`. Used once; an unknown, expired or used upload is `not_found`. |
| `idempotency_key` | string | no | Optional; recommended. A key of your choosing, new for each new action, such as a UUID. Retrying with the same key and the same arguments returns the first result and does nothing again; the same key with different arguments is `idempotency_key_reused`. A key is remembered for 24 hours. |

Returns the JSON of `POST /api/v1/contracts/{contract}/notices` (OpenAPI `recordContractNotice`), unchanged.

### request_upload_url

**Get an upload URL for a PDF.** Scope `contracts:write`. REST operation `requestContractImportUpload`.

The first step of importing an agreement or attaching a notice letter: returns a `document_id` and a signed `upload_url`. The PDF's bytes never pass through this connection: whoever holds the file PUTs it to `upload_url` (the raw bytes, `Content-Type: application/pdf`, no Authorization header, exactly `file_size` bytes) before it expires. Then name the `document_id` in import_agreement or record_contract_notice, once, within 24 hours.

Write: not destructive; changes only this workspace's records; retried safely with the same `idempotency_key`.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `file_name` | string | yes | The PDF's file name, kept with the document. |
| `file_size` | integer, 1 to 52428800 | yes | The exact size in bytes; the PUT must send exactly this many. |
| `idempotency_key` | string | no | Optional; recommended. A key of your choosing, new for each new action, such as a UUID. Retrying with the same key and the same arguments returns the first result and does nothing again; the same key with different arguments is `idempotency_key_reused`. A key is remembered for 24 hours. |

Returns the JSON of `POST /api/v1/contracts/import/uploads` (OpenAPI `requestContractImportUpload`), unchanged.

### import_agreement

**Import a signed agreement.** Scope `contracts:write`. REST operation `importContractDocument`.

Add an agreement executed elsewhere to the workspace's contracts: an original starts a contract, and an amendment, renewal, termination or notice joins the contract named by `contract_id` or `contract_reference`. Upload the PDF first with request_upload_url and pass its `document_id`. Idempotent on `source_system` and `source_id`: importing the same source id again with the same details changes nothing and says `already_imported`. Optionally record the terms it sets, exactly as set_contract_terms would.

Write: not destructive; changes only this workspace's records; retried safely with the same `idempotency_key`.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `kind` | `original`, `amendment`, `renewal`, `termination`, `non_renewal_notice`, `notice`, `other` | yes | What the document is: `original` starts a contract (give `title`) unless the contract named has no original yet; every other kind joins the contract named by `contract_id` or `contract_reference`. |
| `restates` | boolean | no | Only on an `amendment`: it restates the whole agreement. |
| `executed_date` | date | yes | The day it was executed. Places it in the contract's history. |
| `effective_date` | date or null | no | The day it took effect, if different. Independent of the `effective_date` term. |
| `contract_id` | ULID or null | no | The contract's id, a 26-character ULID exactly as a list or another tool returned it. An id that does not exist, or that belongs to another workspace, is `not_found`: the two are the same answer on purpose. |
| `contract_reference` | string or null | no | The contract's reference, unique in the workspace. Names an existing contract or gives a new one its reference. |
| `title` | string or null | no | For a new contract. |
| `counterparties` | list of object | no | For a new contract. |
| `document_id` | ULID | yes | The agreement, a PDF uploaded through request_upload_url. The `document_id` request_upload_url returned, after the PDF was PUT to its `upload_url`. Used once; an unknown, expired or used upload is `not_found`. |
| `source_system` | string | yes | Where it came from: letters, digits and `. _ : / @ -` and spaces. |
| `source_id` | string | yes | Its id there. The import is idempotent on (`source_system`, `source_id`) in the workspace. |
| `source_hash` | string or null | no | The digest the source system gave, hex. |
| `source_hash_algorithm` | `md5`, `sha1`, `sha224`, `sha256`, `sha384`, `sha512`, `sha3-256`, `sha3-512` or null | no | Required with `source_hash`. |
| `terms` | object | no | Optional: terms this document sets, recorded on its instrument exactly as `POST /contracts/{contract}/instruments/{instrument}/terms` would, with the note. Checked as a whole; a refusal imports nothing. |
| `note` | string or null | no | Anything worth keeping with it, for example that one scan holds several documents. Not part of the idempotency comparison. |
| `idempotency_key` | string | no | Optional; recommended. A key of your choosing, new for each new action, such as a UUID. Retrying with the same key and the same arguments returns the first result and does nothing again; the same key with different arguments is `idempotency_key_reused`. A key is remembered for 24 hours. |

Returns the JSON of `POST /api/v1/contracts/import` (OpenAPI `importContractDocument`), unchanged.
<!-- mcp-tool-catalog:end -->

### Not in this release

- **A new document for signature.** Uploading an arbitrary PDF to send needs its fields placed,
  which belongs in the editor; drafts start from published templates.
- **Template editing, webhook endpoints, members.** Managed by people, in the application.

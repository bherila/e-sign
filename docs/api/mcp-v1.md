# The MCP endpoint (`/api/v1/mcp`)

An [MCP](https://modelcontextprotocol.io) server over the native API, so an agent can read a
workspace's envelopes, templates and contracts with the same service credential an
integration uses. Every tool is one `GET` of [the native API](native-v1.md), run in-process
with the caller's own credential; nothing here can see or do anything that REST call cannot.

Implements issue #240, part 1 of #239. Read-only: write tools come with #241.

| | |
|---|---|
| Endpoint | `POST /api/v1/mcp`, Streamable HTTP, JSON responses, no session |
| Tool catalog | `app/Domain/Integration/Mcp/McpToolCatalog.php` (declared once; everything else is derived) |
| Server | `app/Domain/Integration/Mcp`, `app/Http/Controllers/Api/V1/McpController.php` |
| Libraries | [`mcp/sdk`](https://github.com/modelcontextprotocol/php-sdk) for the protocol, [`bherila/mcp-laravel-bridge`](https://github.com/bherila/mcp-laravel-bridge) for the operation registry, schemas, HTTP edge and in-process transport |
| Configuration | `esign.mcp` in `config/esign.php` |
| Tests | `tests/Feature/Integration/Mcp` |

---

## The rules

- **One workspace.** The credential belongs to exactly one workspace and every tool sees that
  workspace and no other. There is no workspace argument. An id from another workspace is
  `not_found`, exactly like an id that does not exist, as on REST.
- **The REST route decides.** A tool call is the REST request: authentication, the scope check,
  tenancy, validation, and the response are the route's. A tool's output schema *is* the REST
  response schema from [`resources/api/openapi-v1.json`](../../resources/api/openapi-v1.json),
  and every result is checked against it before it is sent.
- **Read-only.** Every tool carries `readOnlyHint: true`. Nothing sends, signs, cancels or
  changes anything; `whoami` reports `agents_may_send: false`.
- **No bytes.** Documents are never returned through MCP. `get_envelope_download_links` returns
  short-lived signed links instead.

---

## Connecting

### 1. A credential

The endpoint needs a service credential holding **`mcp:use`**, and each tool needs the scope its
REST route needs. `mcp:use` is an admission ticket, like `compat:firma-v1`: it grants no data by
itself. A read-everything agent credential:

```sh
php artisan esign:credential:issue --workspace=<slug> --label="Agent (read-only)" \
  --scope=mcp:use --scope=envelopes:read --scope=templates:read --scope=contracts:read
```

The secret is printed once ([docs/operations/service-credentials.md](../operations/service-credentials.md)).
Grant only what the agent needs: a credential without `contracts:read` never sees the contract
tools.

### 2. The client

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

There is no OAuth: the service credential is the only way in.

### 3. What the client sees

`initialize` returns `serverInfo` (`name` `esign`, `title`, and `version`), the instructions,
and the names of the tools this credential may use. `serverInfo.version` is `1.0.0+` a
fingerprint of every tool definition, so it changes exactly when a release changes a tool; a
client that caches the tool list per version picks up the change. `tools/list` returns only the
tools whose scopes the credential holds.

---

## The transport

| Request | Answer |
|---|---|
| `POST` with one JSON-RPC message | `200` with the JSON-RPC response; `202` for a notification |
| `POST` with a JSON-RPC batch | `400`, JSON-RPC `-32600` |
| `GET` (open an SSE stream), `DELETE` (end a session) | `405`: there is no session and no stream |
| `OPTIONS` | The CORS preflight, answered for an allow-listed `Origin` only |

**Stateless.** `initialize` returns no `Mcp-Session-Id` and none is required: every request
stands alone, authenticated by its own `Authorization` header. Send `Mcp-Protocol-Version` after
`initialize`, as the specification asks.

**Origin.** A request with a browser `Origin` that is not in `ESIGN_MCP_ALLOWED_ORIGINS` is
refused with `403`, as the MCP specification requires of an HTTP server. The list is empty by
default, so only non-browser clients (which send no `Origin`) are served. The `Host` must be the
one in `APP_URL`.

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
`not_completed`, `unsupported`, `validation_failed`, `invalid_cursor`. A tool the credential lacks
the scope for is not listed; called by name anyway, it answers `insufficient_scope` with
`details.required_scope`, as the REST route would.

**A request that is not a valid call** is a JSON-RPC error: an unknown tool name, or arguments
that do not match the tool's input schema (an extra property, an id that is not a ULID) are
`-32602`, with the failing JSON pointer in `error.data.validation_errors`.

**Before MCP is reached**, the endpoint answers like the REST API: `401 invalid_credential` with
no or a bad credential, `403 insufficient_scope` (`details.required_scope: "mcp:use"`) for a
credential without `mcp:use`, and `404 not_found` when the endpoint is switched off. A refused
`Origin` or `Host`, an oversized body and a batch are answered by the HTTP edge, in front of the
REST error boundary, with a plain `{"message": ...}` or a JSON-RPC error.

---

## Configuration

| Key | Env | Default | |
|---|---|---|---|
| `esign.mcp.enabled` | `ESIGN_MCP_ENABLED` | `true` | The kill switch. `false` makes `/api/v1/mcp` answer `404 not_found` like any address that does not exist. Read on every request, not when routes are cached; with a cached configuration, rebuild it after changing the variable. REST is unaffected. |
| `esign.mcp.allowed_origins` | `ESIGN_MCP_ALLOWED_ORIGINS` | empty | Comma-separated browser origins allowed to call the endpoint. |
| `esign.mcp.max_request_bytes` | `ESIGN_MCP_MAX_REQUEST_BYTES` | `262144` | The largest request body accepted; a larger one is `413`. |
| `esign.mcp.max_response_bytes` | `ESIGN_MCP_MAX_RESPONSE_BYTES` | `4194304` | The largest response sent; a larger one is replaced by a JSON-RPC `-32603` error. Lists are paged, so only a very large single envelope or contract comes near it. |

The switch defaults on because nothing is reachable without `mcp:use`, which no credential
holds until an operator issues one. Turning it off is the way to stop every agent at once
without revoking each credential.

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

Every tool is `readOnlyHint: true` and `openWorldHint: false`. The full input and output JSON
Schemas are what `tools/list` returns.

<!-- mcp-tool-catalog:start (generated; edit app/Domain/Integration/Mcp/McpToolCatalog.php, then run the test with UPDATE_MCP_CATALOG=1) -->

| Tool | Scope | Calls |
|---|---|---|
| [`whoami`](#whoami) | `mcp:use` | `GET /api/v1/me` |
| [`list_envelopes`](#list_envelopes) | `envelopes:read` | `GET /api/v1/envelopes` |
| [`get_envelope`](#get_envelope) | `envelopes:read` | `GET /api/v1/envelopes/{envelope}`<br>`GET /api/v1/envelopes/{envelope}/values` |
| [`get_envelope_events`](#get_envelope_events) | `envelopes:read` | `GET /api/v1/envelopes/{envelope}/events` |
| [`get_envelope_download_links`](#get_envelope_download_links) | `envelopes:read` | `GET /api/v1/envelopes/{envelope}/download-links` |
| [`list_templates`](#list_templates) | `templates:read` | `GET /api/v1/templates` |
| [`get_template`](#get_template) | `templates:read` | `GET /api/v1/templates/{template}` |
| [`list_contracts`](#list_contracts) | `contracts:read` | `GET /api/v1/contracts` |
| [`get_contract`](#get_contract) | `contracts:read` | `GET /api/v1/contracts/{contract}` |
| [`get_contract_history`](#get_contract_history) | `contracts:read` | `GET /api/v1/contracts/{contract}/history` |

### whoami

**Who am I.** Scope `mcp:use`. REST operation `getPrincipal`.

Describe the credential this connection uses: the one workspace it belongs to (every other tool sees that workspace and no other), its label and expiry, the scopes it holds, and `agents_may_send`, whether this connection may send envelopes for signature. It is always false: every tool here only reads. Call it first to learn which workspace you are in and which tools your scopes allow.

No arguments: send `{}`.

Returns the JSON of `GET /api/v1/me` (OpenAPI `getPrincipal`), with `agents_may_send`, always `false`.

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
| `status` | list of `pending`, `active`, `expiring`, `expired`, `terminated`, `superseded` | no | Only contracts with one of these statuses. `pending` has not taken effect yet; `active` is in force; `expiring` is in force and ends or reaches its notice deadline soon; `expired` reached its end; `terminated` was ended by notice. `superseded` is reserved and matches nothing yet. |
| `reference` | string | no | The workspace's own reference for the contract, matched exactly. |
| `counterparty` | string | no | Text to find in a counterparty's name or email address, as a case-insensitive substring. |
| `expiring_before` | ULID | no | A date, YYYY-MM-DD, inclusive: contracts that have not ended and either end on or before it, or have a notice deadline between today and it. Use it to find renewals and notice deadlines coming up. |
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
<!-- mcp-tool-catalog:end -->

### Not in this release

- **The fields a sender fills, on a template.** `get_template` returns each version's recipient
  roles and `term_roles`, which is what the REST resource carries; the field schema itself is not
  on the native API yet. It belongs with the write tools in #241, where a sender would fill them.

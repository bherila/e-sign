# The native API (`/api/v1`)

The HTTP surface an integration is meant to build against. It and the Firma-compatible facade
under `/functions/v1/signing-request-api` call the same domain services; there is one signing
state machine and neither surface holds signing rules
([docs/ARCHITECTURE.md](../ARCHITECTURE.md)).

Implements issue #32.

| | |
|---|---|
| Contract | [`resources/api/openapi-v1.json`](../../resources/api/openapi-v1.json), served at `GET /api/v1/openapi.json` |
| Routes | `routes/api.php` |
| HTTP | `app/Http/Controllers/Api/V1`, `app/Http/Requests/Api/V1`, `app/Http/Resources/Api/V1`, `app/Http/Middleware/Api` |
| Services | `app/Domain/Integration/Native` |
| Tables | `api_idempotency_keys`; reads `artifacts` |
| Tests | `tests/Feature/Integration/Native` |

---

## The one rule to read first

**There is no workspace parameter anywhere in this API.** The credential you present belongs
to exactly one workspace, and that is the tenant for every lookup — never an id from a URL,
never a field in a body. Every query is constrained by it *before* the identifier from the
request is used.

The visible consequence is that an id belonging to another workspace answers **404**, exactly
like an id that does not exist anywhere. That is deliberate: a 403 would confirm the id
exists, and one forgotten comparison is a cross-tenant read
(`docs/HANDOFF.md` §10, "identifiers and foreign keys must not bypass scope").

---

## Authentication

Two ways in, accepted on every route below:

1. **A service credential** — an integration's own key, issued by an operator for one workspace
   ([below](#service-credentials)).
2. **A person's OAuth connection** — an agent acting for one person in one of their workspaces,
   which the person approves in the browser ([below](#oauth-for-a-persons-agent)). Only where the
   deployment has turned the OAuth server on.

### Service credentials

A service credential in `Authorization`. Both syntaxes authenticate and are equivalent:

```http
Authorization: esk_k3n9x2ab7q1z_p8w2r6m0v4t1y7c3q9j5h2n8b4d6f0s
Authorization: Bearer esk_k3n9x2ab7q1z_p8w2r6m0v4t1y7c3q9j5h2n8b4d6f0s
```

Use `Bearer`. The raw form is accepted because the API this application is compatible with
sends its key with no scheme, and the facade would not be compatible without it
([docs/operations/service-credentials.md](../operations/service-credentials.md)).

Credentials are issued, rotated, and revoked from the console. There is no self-service route,
and there is no way to read a secret back — only a salted digest is stored, so a lost secret is
rotated, never recovered.

`GET /api/v1/me` is the first call to make: it tells you which workspace you are in, which you
cannot otherwise discover, and which scopes you hold.

**Failed authentications are counted, successful ones are not.** A client address that presents
an unusable credential more than `ESIGN_API_AUTH_FAILURES_PER_MINUTE` times (30) in a minute is
answered `429 too_many_requests` with `Retry-After` until the window passes. A working
integration never meets this: authenticating correctly costs nothing against the budget, however
often you call. It exists because nothing else on this surface limited anything, and each failed
attempt cost a query and a log line
([docs/security/review-2026-09.md](../security/review-2026-09.md), finding A-1). Set the value to
`0` where an edge proxy already owns the ceiling.

### OAuth for a person's agent

Where the deployment has configured its token signing keys
([docs/operations/agent-oauth.md](../operations/agent-oauth.md)), e-sign is also an OAuth 2.1
authorization server, and an agent can act **for one person in one workspace** with a short-lived
access token instead of a shared key (issue #242). The flow a client library runs by itself:

1. **Discovery.** A request without a token is answered `401` with
   `WWW-Authenticate: Bearer ..., resource_metadata="<origin>/.well-known/oauth-protected-resource/api/v1"`.
   That document (RFC 9728) names the resource, `<origin>/api/v1`, and the authorization server;
   `/.well-known/oauth-authorization-server` (RFC 8414) lists its endpoints and scopes.
2. **Registration.** The client registers itself at `POST /oauth/register` (RFC 7591) as a public
   client: no secret, `token_endpoint_auth_method` `none`, a loopback or HTTPS redirect URI.
3. **Consent.** The person signs in and is sent to `GET /oauth/authorize` with S256 PKCE and
   `resource=<origin>/api/v1`. The screen names the client, lists what it asks for, and makes the
   person **pick one workspace** from those they belong to, with their role in each. A workspace
   they do not belong to is refused (`403`), and nothing the client sends can choose it for them.
4. **Token.** `POST /oauth/token` exchanges the code (with `code_verifier` and the same
   `resource`). Access tokens last 15 minutes; refresh tokens 30 days, and each is used once.
5. **Calls.** `Authorization: Bearer <access token>`, exactly like a service credential.

What a call may do is decided again on every request:

- **One workspace.** The token is bound, on the server, to the workspace the person picked. It
  never reads or writes another, even one the same person belongs to.
- **The role is a ceiling.** The token's scopes count only as far as the person's role in that
  workspace allows them today ([the map](#scopes-and-roles)). An `auditor` connection reads and
  never writes, whatever it was granted; a role change applies to the next request, and removing
  the person from the workspace revokes the connection's tokens there.
- **One audience.** A token for `<origin>/api/v1` is refused by the MCP endpoint and a token for
  the MCP endpoint is refused here, both `401 invalid_credential` with the challenge above.
- **A disabled account** cannot hold or use a connection.

`GET /me` answers an OAuth caller with `credential: null` and a `connection` (`type` `oauth`, the
client's id and name, and `resource`), the `person`, their `role`, the workspace, and the scopes in
effect now. What the connection writes is audited as the person, with the client's id and name
(`oauth_client`) beside it. `compat:firma-v1` is never available over OAuth: the compatibility
facade takes service credentials only.

A connection also follows the person's **agent permissions** in the workspace
([workspace-settings.md](../operations/workspace-settings.md#agent-permissions)), set by owners and
administrators for each member and narrowed by the person themselves:

- **Connect.** While the person may not connect agents to the workspace, consent cannot choose it,
  no token is issued or refreshed for it, and a token already held is answered `401`; turning it
  off revokes every token their clients hold there.
- **Send.** Unless the person's agents may send, cancelling an envelope and resending an
  invitation (`POST /envelopes/{envelope}/cancel`,
  `POST /envelopes/{envelope}/recipients/{recipient}/resend`) answer `403 agent_send_disabled`
  before anything runs, and nothing is stored against the `Idempotency-Key`, so the same request
  works once it is allowed. Sending (`POST /envelopes/{envelope}/send`) asks instead: it answers
  `202` with a send request for a person to approve ([Asking to send](#asking-to-send)). A
  caller without `envelopes:write` is told `insufficient_scope` first. Everything else, drafts
  included, is unaffected; the MCP send tools follow the same permission
  ([mcp-v1.md](mcp-v1.md#sending)).

Service credentials are not affected: an integration sends as its scopes allow.

There is deliberately **no** overall request limit on this API. Choosing one without knowing an
integration's polling volume is an outage waiting for a busy afternoon; rate limiting the whole
surface belongs at the edge, where the operator can see the traffic.

### Scopes

| Scope | Endpoints |
|---|---|
| `templates:read` | `GET /templates`, `GET /templates/{template}` |
| `envelopes:read` | `GET /envelopes/{envelope}` and everything under it |
| `envelopes:write` | `POST /envelopes`, `PATCH`, `send`, `cancel`, `recipients/{recipient}/resend` |
| `contracts:read` | `GET /contracts`, `GET /contracts/{contract}`, `GET /contracts/{contract}/history`, `GET /contracts/{contract}/instruments/{instrument}/document` |
| `contracts:write` | `POST /contracts/{contract}/instruments/{instrument}/terms`, `POST /contracts/{contract}/notices`, `POST /contracts/{contract}/instruments/{instrument}/move`, `POST /contracts/import`, `POST /contracts/import/manifests`, `POST /contracts/import/uploads`; and, with `envelopes:write`, a `contract` on `POST /envelopes` or `PATCH /envelopes/{envelope}` |
| `webhooks:manage` | everything under `/webhooks/endpoints` |
| `mcp:use` | `/mcp`, the MCP endpoint ([mcp-v1.md](mcp-v1.md)). Admission only: each tool also needs the scope of the route it calls |
| *(none)* | `GET /me`, `GET /openapi.json` |

#### Scopes and roles

An OAuth connection's scopes are cut down to the person's role in its workspace
(`App\Domain\Identity\OAuth\AgentScopeCeiling`, the only place this is decided):

| Role | Scopes a connection may use |
|---|---|
| `owner`, `admin` | every scope above except `compat:firma-v1` |
| `sender` | every scope above except `webhooks:manage` and `compat:firma-v1` |
| `auditor` | `envelopes:read`, `templates:read`, `contracts:read`, `mcp:use` |

**Nothing is implied.** `envelopes:write` does not grant `envelopes:read`; an integration that
reads and writes is granted both. Implication rules read as convenience and behave as privilege
escalation the first time a scope is added in the wrong place.

`GET /me` needs authentication and no scope: every credential may ask what it is, and the
answer contains nothing the caller did not already hold. `GET /openapi.json` needs neither,
because a client generator has to read the contract before anyone has issued a key.

---

## Errors

Every failure, on every endpoint:

```json
{
  "error": {
    "code": "illegal_transition",
    "message": "Cannot send an envelope in state \"sent\".",
    "details": { "transition": "send", "from": "sent" }
  }
}
```

Switch on `code`. It is stable and renaming one is a breaking change; the message is for a
human reading a log, and `details` appears only when there is something structured to say.

| Code | Status | Means |
|---|---|---|
| `invalid_credential` | 401 | No credential, or one that is unknown, revoked, or expired |
| `insufficient_scope` | 403 | Valid credential, not granted the scope this route names (`details.required_scope`) |
| `agent_send_disabled` | 403 | A person's agent asked to cancel or resend while that person's agents may not send ([OAuth](#oauth-for-a-persons-agent)); sending is asked for instead ([Asking to send](#asking-to-send)) |
| `not_found` | 404 | No such resource **in your workspace** — identical to one that does not exist |
| `method_not_allowed` | 405 | |
| `illegal_transition` | 409 | The move is illegal from this state, whoever asks (`details.transition`, `details.from`) |
| `conflict` | 409 | The move was legal and somebody else made it first — re-read and retry |
| `import_conflict` | 409 | This source id was already imported with different details (`details.differences`, and the first import's `contract_id` and `instrument_id`) |
| `not_completed` | 409 | Artifacts asked for before the envelope completed |
| `idempotency_key_in_flight` | 409 | A request with this key is still running |
| `validation_failed` | 422 | The body did not validate (`details.fields`) |
| `idempotency_key_reused` | 422 | The same key with a different request |
| `invalid_cursor` | 422 | A cursor this API did not issue |
| `send_preconditions_failed` | 422 | Not sendable; `details.problems` lists **every** reason |
| `field_rejected` | 422 | A value was refused (`details.field`, `details.reason`) |
| `invalid_snapshot` | 422 | The envelope could not be built from what was given |
| `unknown_recipient` | 422 | A recipient id the schema does not declare |
| `template_state` | 422 | A template, version, or document is not usable for this call |
| `destination_refused` | 422 | A webhook URL the outbound policy will not call |
| `unknown_event_name` | 422 | An event name that is neither in the profile nor prefixed `esign.` |
| `too_many_requests` | 429 | Too many **failed** authentications from this client address in the last minute; `Retry-After` says how long |
| `unsupported` | 501 | Declared here and not implemented in this build — never a successful no-op |
| `document_unavailable` | 503 | A document could not be read because of a failure on the service side — for example while resolving anchors at send. Nothing about the request needs to change, nothing changed, and `details.retryable` is `true` |
| `identity_provider_unavailable` | 503 | OAuth (agent) callers only, while provider identity enforcement is on: the identity provider could not confirm the person is still active. Nothing ran and the token is not revoked; `details.retryable` is `true` and `Retry-After` says when to try again ([provider-identity.md](../operations/provider-identity.md)) |
| `internal_error` | 500 | Something unanticipated; the detail is in the server's log, not in your body |

A `409` is never retried into success by the same request. A `422` usually is, after you fix
what it named.

**Nothing leaks.** No body carries a stack trace, a file path, SQL, or the class name of an
unexpected failure. That is asserted in
`tests/Feature/Integration/Native/NativeApiErrorShapeTest.php` against production settings.

---

## Idempotency

Send `Idempotency-Key` on any `POST`, `PATCH`, or `DELETE`:

```http
POST /api/v1/envelopes
Idempotency-Key: 3f7d1c2e-...
```

- **Same key, same request** → the first response, byte for byte, with
  `Idempotency-Replayed: true`. Same envelope id, same everything.
- **Same key, different request** → `422 idempotency_key_reused`. That is a client bug —
  usually a key reused across two calls — and answering it with the first call's response
  would be a silent no-op on a call you believe you made.
- **Same key while the first attempt is still running** → `409 idempotency_key_in_flight`.
  Retry once it finishes.
- **Keys expire after 24 hours.** Past that the key is not a record of anything, so a retry is
  a real attempt rather than a replay of day-old content.
- **A replay is authorized like a fresh call.** The key belongs to the credential, or for an OAuth
  connection to the person, workspace and client (so a retry still replays after a token
  refresh), but the scopes the route and the body need are checked against what you hold *now*
  before anything is replayed. If the person's role changed, the connection was granted less, or
  the credential was revoked, the retry gets that `401` or `403`, not the stored response.

Two details worth knowing:

- **Only successful responses are replayed.** A failure releases the key, so a request you fix
  and retry under the same key is a real attempt. Replaying a transient 500 would make it
  permanent, and replaying a 422 would freeze a validation error you have since fixed.
- **The request digest covers the method, the path, the query string, and the body.** The query
  string is part of it because every endpoint here validates `$request->all()`, which merges the
  query — so `?grace_hours=24` and `?grace_hours=0` are two different requests and must not
  share an answer. They did, until
  [docs/security/review-2026-09.md](../security/review-2026-09.md) finding A-3.
- **The digest ignores JSON object key order, and query parameter order.** A client that
  serialises its map or its query differently on the retry still replays rather than being told
  it reused the key.
- **A recorded body is encrypted at rest.** Two endpoints return a webhook signing secret, so a
  cached copy in cleartext would have contradicted "only ciphertext is stored" one table over
  (finding A-2).

Keys are scoped to the **credential**, not the workspace: two integrations sharing a tenant
generate keys independently, and a collision between them must not make one replay the other's
response. For an OAuth caller the owner is the person, the workspace and the client together, so
a person's two agents, or one agent in two workspaces, never replay each other either.

The table is pruned hourly by `esign:api:prune-idempotency-keys`
(scheduled in `routes/console.php`).

Idempotency is ours, not the upstream contract's; `docs/HANDOFF.md` §10 calls for exactly this
where the upstream contract lacks it.

---

## Observability

**Every response carries `X-Request-Id`**, a ULID the server generates for the request, errors
and refusals included. Quote it when reporting a problem: it is on every log line the request
wrote. An `X-Request-Id` the client sends is ignored, not echoed or logged, because a client could
put anything in it. An MCP tool's in-process REST call keeps the MCP request's id
([mcp-v1.md](mcp-v1.md#observability)).

**Every request an agent makes with a person's OAuth token** writes one structured line, `API
agent request`, at `info`, to the default log channel, after the error boundary has rendered any
failure:

```json
{"method": "POST", "route": "/api/v1/envelopes/{envelope}/send", "status": 200, "duration_ms": 31.4,
 "via": "rest", "request_id": "01J…", "caller_kind": "oauth", "workspace_id": 7,
 "oauth_client_id": "…", "person_ref": "prs_…", "connection_id": "01J…", "token_ref": "tok_…",
 "idempotency": "first"}
```

| Field | |
|---|---|
| `method`, `route`, `status` | the route's **template**, never its path: no id from the URL, nothing from the query |
| `duration_ms` | from the request reaching the line's middleware to its response |
| `via` | `rest` for a request from outside; `mcp` for the in-process call an MCP tool made |
| `request_id` | the response's `X-Request-Id` |
| `workspace_id` | the workspace's internal id |
| `oauth_client_id` | the OAuth client's id |
| `person_ref` | the person, as `prs_` and 20 hex characters: an HMAC-SHA256 of their internal user id under a key derived from `APP_KEY`. Stable for a person, meaningless without the key. Never a name or an email address |
| `connection_id` | the public id of the connection (this person, this client, this workspace): the id the Connected agents page and the `identity.agent_connection_disconnected` audit event name. It survives every refresh, disconnect and fresh consent, so it names the connection, not a refresh-token family: each consent starts a new family, and a disconnect ends the connection's generation ([agent-oauth.md](../operations/agent-oauth.md#generations)) |
| `token_ref` | the access token used, as `tok_` and 20 hex characters: an HMAC of its id (`jti`), never of the token. It changes on every refresh and every fresh consent |
| `idempotency` | for a write: `none` (no `Idempotency-Key`), `first` (a new key, claimed and run), `replayed` (the stored response, nothing ran) or `refused` (`idempotency_key_reused`, `idempotency_key_in_flight`, or a key too long). Null for a read, and for a write refused before the idempotency layer (authentication, scope) |

**Never logged:** the token or any part of it, the idempotency key, the body, the query, header
values, response contents (a webhook secret among them), and anyone's name or email address.
`tests/Feature/Integration/OAuth/AgentRequestLogTest.php` puts a marker in the person's name and
email, the query, the body and the key, and checks that no line logged during the request
contains it, the token, the refresh token or the token's id.

A refused OAuth token writes the warning `OAuth access token authentication failed.` instead,
with its `reason` and `request_id`. A service credential's requests write no line here; it is
named by its public `esk_…` prefix on the MCP endpoint's lines.

**Diagnosing a disconnect race or a repeated write.** Filter on `connection_id` and order by
time: a call after `identity.agent_connection_disconnected` for the same connection is either a
refusal (the warning above, `connection_ended` for a token from before the disconnect) or a
different `token_ref`, from a fresh consent. Two writes with the
same effect are told apart by `idempotency`: `first` then `replayed` is a retry the key absorbed;
`none` twice, or `first` twice under different `request_id`s, is two actions. To check whether a
line names a given person, compute their reference (`php artisan tinker`,
`App\Domain\Identity\OAuth\LogPseudonym::person($userId)`) and compare; the reverse is not
possible. Rotating `APP_KEY` changes every reference from then on.

---

## Pagination

Cursor-based, on every list:

```http
GET /api/v1/templates?limit=50
GET /api/v1/templates?limit=50&cursor=Apl7Bl7tvMWdKKmDdcFVlJNbz_9KedWo9z3pBNk0RE1WXXgp1Q
```

```json
{ "data": [ … ], "meta": { "next_cursor": "Apl7Bl7tvMWdKKmDdcFVlJNbz_9KedWo9z3pBNk0RE1WXXgp1Q" } }
```

`next_cursor` is null on the last page. Pass it back unchanged, with the same filters. It is
opaque in fact, not only by convention: a sealed, URL-safe string of about fifty characters that
decodes to nothing a caller can read and is valid only on the list that issued it. A value this API did not issue — a modified one, one from
another list, or one issued before cursors were sealed (those were `v1` cursors, a readable
row number; [`docs/security/review-2026-09.md`](../security/review-2026-09.md) finding A-8) —
is `422 invalid_cursor`; start again without `cursor`. A cursor you persist, such as an event-feed
position, survives an `APP_KEY` rotation that keeps the old key in `APP_PREVIOUS_KEYS`, and not
one that drops it. `limit` defaults to 25 and is **clamped** to 100 rather than refused, because
a client asking for 500 wants as many as it can have.

There is no total and no page number. Counting a tenant's rows on every request buys a number
that is stale before it renders, and there are no pages to number in a keyset scheme — which is
the point: a cursor cannot skip or repeat a row when something is inserted mid-scan.

Collections bounded by an envelope's own field schema — recipients, values, artifacts — are
returned whole and still carry `meta.next_cursor: null`, so one paging loop works everywhere.

---

## Endpoints

| Method | Path | Scope | Notes |
|---|---|---|---|
| `GET` | `/openapi.json` | — | This API's OpenAPI 3.1 document. Unauthenticated. |
| `GET` | `/me` | — | Credential, workspace, scopes. |
| `GET` | `/templates` | `templates:read` | Paginated. Published versions only. |
| `GET` | `/templates/{template}` | `templates:read` | With the published version history. |
| `GET` | `/envelopes` | `envelopes:read` | Paginated, newest first. `?state=` (comma-separated), `?q=` (title or party), `?created_from=`, `?created_before=`, `?completed_from=`, `?completed_before=`, `?recipient_email=`. |
| `POST` | `/envelopes` | `envelopes:write` | From a template version, **or** a document (`document_id`) or document set (`document_ids`) + field schema. |
| `GET` | `/envelopes/{envelope}` | `envelopes:read` | The polling endpoint. |
| `PATCH` | `/envelopes/{envelope}` | `envelopes:write` | Drafts only: the title, prefills, contact corrections, and the contract it is sent against. |
| `POST` | `/envelopes/{envelope}/send` | `envelopes:write` | Issues the invitations; `202` with a send request when the caller may not send. |
| `POST` | `/envelopes/{envelope}/cancel` | `envelopes:write` | Withdraws it, with a reason. |
| `POST` | `/envelopes/{envelope}/recipients/{recipient}/resend` | `envelopes:write` | A fresh invitation for the recipient being waited on; the old link stops working. |
| `GET` | `/envelopes/{envelope}/recipients` | `envelopes:read` | In signing order. |
| `GET` | `/envelopes/{envelope}/values` | `envelopes:read` | `?include=images` for signature bytes. |
| `GET` | `/envelopes/{envelope}/events` | `envelopes:read` | Paginated; the pull half of the webhook feed. |
| `GET` | `/envelopes/{envelope}/artifacts` | `envelopes:read` | 409 until the envelope completes. |
| `GET` | `/envelopes/{envelope}/artifacts/{artifact}/download` | `envelopes:read` | Streams the bytes. |
| `GET` | `/envelopes/{envelope}/evidence-bundle` | `envelopes:read` | The whole evidence export as one zip. |
| `GET` | `/envelopes/{envelope}/download-links` | `envelopes:read` | Signed links to the same files, valid fifteen minutes, for someone without a credential. |
| `GET` | *a `url` returned by `download-links`* | none — the signed URL | Streams one file. |
| `GET` | `/contracts` | `contracts:read` | Paginated, newest first. `?status=`, `?reference=`, `?counterparty=`, `?expiring_before=`. |
| `GET` | `/contracts/{contract}` | `contracts:read` | With its instruments, in order, its effective terms and their history. |
| `POST` | `/contracts/{contract}/instruments/{instrument}/terms` | `contracts:write` | Records terms on one instrument, with a reason. Returns the contract. |
| `GET` | `/contracts/{contract}/history` | `contracts:read` | Every change to the contract, oldest first, paginated. |
| `POST` | `/contracts/{contract}/notices` | `contracts:write` | Records a termination, non-renewal or other notice given without a signature. Returns the contract and the instrument. |
| `POST` | `/contracts/{contract}/instruments/{instrument}/move` | `contracts:write` | Moves an instrument to another contract in the workspace, with a reason. Returns both contracts. |
| `GET` | `/contracts/{contract}/instruments/{instrument}/document` | `contracts:read` | An imported instrument's PDF, or a recorded notice's letter, exactly as received. |
| `POST` | `/contracts/import` | `contracts:write` | Imports one agreement executed elsewhere. Idempotent on its source id. |
| `POST` | `/contracts/import/manifests` | `contracts:write` | Up to 200 uploaded documents, JSON or CSV; one outcome per line. |
| `POST` | `/contracts/import/uploads` | `contracts:write` | Upload-first: returns a `document_id` and a signed URL. |
| `PUT` | *the `upload_url` returned* | none — the signed URL | The raw PDF bytes, up to 50 MB. |
| `GET` | `/webhooks/endpoints` | `webhooks:manage` | Paginated. |
| `POST` | `/webhooks/endpoints` | `webhooks:manage` | Returns the secret **once**. |
| `PATCH` | `/webhooks/endpoints/{endpoint}` | `webhooks:manage` | Only the keys you send are applied. |
| `DELETE` | `/webhooks/endpoints/{endpoint}` | `webhooks:manage` | Retires it; the row is kept. |
| `POST` | `/webhooks/endpoints/{endpoint}/rotate-secret` | `webhooks:manage` | Returns the new secret **once**. |

`/mcp` is the MCP endpoint over these routes, JSON-RPC rather than REST, and is described in
[mcp-v1.md](mcp-v1.md) rather than in the OpenAPI document.

### Templates

`GET /templates` and `GET /templates/{template}` show published versions only, each with its
`id`, `version`, `published_at`, the `document` it copies, `field_schema_sha256`,
`consent_policy_version`, the `recipients` to address, and `term_roles`: field id to the
contract term that field's value becomes when an envelope sent from the version completes
(`effective_date`, `term_end`, `auto_renew`, `renewal_term_months`, `notice_period_days`,
`termination_effective_date`), `{}` when none. Roles are set on a draft in the workspace (the
template editor, or `term_roles` on the template version endpoint) and frozen when it is
published; this API does not write templates. See
[docs/contracts/README.md](../contracts/README.md#terms-from-signed-field-values).

Each version also lists `sender_fields`: the fields only the sender can fill, as `values` on
`POST /envelopes` or `PATCH /envelopes/{envelope}`, each with its `id`, `label`, `alias`, `type`,
`recipient_id`, `required` and `read_only`. That is a `read_only` field (signers see it as
written), and a field whose recipient acts only after the content is frozen: a later stage, a
second party sharing the first stage, or anyone in parallel mode. `send` refuses a `required`
one left empty. Signature, initials and date-signed fields are never listed. It is the rule the
sender's compose page uses.

### Listing envelopes

```http
GET /api/v1/envelopes?state=sent,in_progress&q=acme&limit=50
```

Newest first, cursor-paginated like every list. Each row is a summary — id, title, state, the
lifecycle timestamps and the recipients — without the digests and document set, which
`GET /envelopes/{id}` returns. `state` takes one or more states, comma-separated; an unknown one
is `422 validation_failed` naming the alternatives rather than a filter that silently matches
everything. `q` is a plain substring of the title or a party's name or address: `%` and `_` in
it are literal.

```http
GET /api/v1/envelopes?completed_from=2026-11-01&completed_before=2026-12-01&recipient_email=pat@example.com
```

`created_from`/`created_before` and `completed_from`/`completed_before` bound when the envelope
was created and when it completed. Each takes a date (`2026-11-01`, midnight UTC) or an RFC 3339
date-time with its offset (`2026-11-01T09:00:00-05:00`); anything else, including a date that
does not exist, is `422 validation_failed` naming the parameter. The ranges are half-open,
`_from` inclusive and `_before` exclusive, so November and December never share a row. A
completion bound leaves out every envelope that has not completed. `recipient_email` is one
recipient's exact address, case-insensitive; use `q` for part of one. Every filter given must
hold.

### Creating an envelope

Exactly one source, never both:

```http
POST /api/v1/envelopes
Idempotency-Key: 3f7d1c2e-...

{
  "template_version_id": "01JC…",
  "title": "NDA — Acme Ltd",
  "expires_in_hours": 72,
  "recipients": [
    { "id": "buyer",  "name": "Dana Buyer", "email": "dana@buyer.example" },
    { "id": "seller", "name": "Sam Seller", "email": "sam@seller.example" }
  ],
  "values": { "agreement_effective_date": "2026-02-01" }
}
```

`recipients[].id` is the **schema** recipient id — the handle a field uses to find its owner —
not the recipient's own public id. Fields are never owned by signing order and never by email
address. The names and addresses you give here are written into the copied field schema before
anything is persisted, so the envelope, its recipients, and their identity snapshots agree from
the first row written. An id the schema does not declare is `422 unknown_recipient`, never
quietly ignored.

The alternative source is a document plus the `field_schema` to place on it: `document_id` for
one document, or `document_ids` for a set of 2 to 20, in order, with fields placed on absolute
page numbers across the set ([`docs/preparation/document-sets.md`](../preparation/document-sets.md)).
A set, or a single document, with more pages in all than `ESIGN_DOCUMENTS_MAX_SET_PAGES` (default
1,500) is `422 invalid_snapshot` with `details.reason: max_pages_exceeded`, and nothing is created.
Exactly one of `template_version_id`, `document_id` or `document_ids` is required; sending more
than one, or none, is a `422`.

`expires_in_hours` is the one field where absent and null differ: omit it for the seven-day
default, or send `null` for an envelope that never expires.

`allow_decline` and `show_save_for_later` (booleans, nullable) control the signer's Decline and
"Save and finish later" buttons. `null` means the workspace decides, and below that the
deployment default (both `true`). From a template, omitting a key copies the template's value
and sending one — `null` included — replaces it. With `allow_decline` resolved `false` the
service refuses a decline as well as hiding the button; only the sender can then stop the
agreement, by cancelling it.

An envelope **copies** its source. A template edited tomorrow cannot change an agreement that
is already out for signature. That includes the version's `term_roles`: an envelope from a
template records those fields' values as contract terms when it completes. An envelope from a
document has none.

Creation does not send. The envelope is a draft until you call `send`.

#### Sending against a contract

By default a completed envelope starts a contract of its own. To make it an amendment,
renewal, termination, notice or other document of a contract that already exists, name the
contract and the kind:

```http
POST /api/v1/envelopes

{
  "template_version_id": "01JC…",
  "recipients": [ … ],
  "contract": { "id": "01JD…", "kind": "amendment", "restates": false, "effective_date": "2026-07-01" }
}
```

- `contract.id` or `contract.reference` (exactly one) names a contract in the credential's
  workspace; anything else is `422` on that field. `kind` is `amendment`, `renewal`,
  `termination`, `non_renewal_notice`, `notice` or `other` — never `original`. `restates` is for
  an amendment only. `effective_date` is optional.
- It needs `contracts:write` as well as `envelopes:write`: without it the request is
  `403 insufficient_scope` and nothing is created.
- `PATCH /envelopes/{id}` sets or replaces it with an object, and clears it with
  `"contract": null`, while the envelope is a draft; once sent it is `409` with
  `details.reason: envelope_not_draft`. Leaving `contract` out of a patch leaves it alone.
- Every envelope resource carries `contract`: `null`, or the contract, kind, restates and
  effective date, plus `instrument_id` and `instrument_contract_id` once it has completed and
  been attached. An envelope sent against no contract reports `null` until it completes, then
  the contract it started, with `kind: "original"`, so every completed envelope names its
  contract.
- When it completes, the envelope is attached to the contract in date order. A `termination`
  sent with an `effective_date` also records the contract's `termination_effective_date`, so
  its status follows at once. If the contract were no longer in the workspace by then, the
  envelope starts a contract of its own, flagged, and the history says why.
- An envelope from a template with `term_roles` records those values on its new instrument,
  overriding the contract's earlier terms field by field. An `effective_date` given here wins:
  fields with the `effective_date` or `termination_effective_date` role are then skipped. See
  [docs/contracts/README.md](../contracts/README.md#sending-against-a-contract).

Every envelope carries `console_url`: where a person in the workspace opens it in the
application, to review a draft and send it, or to follow it. It needs a signed-in member and
grants nothing by itself.

A draft's `title` can be changed with `PATCH /envelopes/{envelope}`; recipients see it in their
invitation. Once the envelope is sent it is `409 illegal_transition`, like every other change.

### Sending

`send` is the last cheap moment. After it, correcting material content means a new envelope
with renewed signatures, so the gate is strict — and it reports **every** problem at once under
`details.problems` rather than making you discover the next one after fixing the previous.

A requested `assurance_level` this deployment cannot actually meet is one of those problems. It
is never silently downgraded (`docs/HANDOFF.md` §9).

#### Asking to send

A caller that may not send — a person's agent whose agent permissions do not let it send — does
not get `403` from `send`. Nothing is sent: a **send request** is recorded on the draft and the
answer is `202 Accepted` with the draft, its `send_request`, and `"approval": "pending"`. The
person the agent acts for and the workspace's owners and administrators are emailed, and see the
request on the agreement (`console_url`) with exactly what would be sent. One of them approves it
(the envelope is sent as them, through the ordinary send) or declines it, with an optional reason
([workspace-settings.md](../operations/workspace-settings.md#send-requests)).

- **Follow it** with `GET /envelopes/{envelope}`: `send_request.state` is `pending`, `approved`
  (and `state` is `sent`), `declined` (with `decline_reason`), `expired`, or `invalidated` (with
  `invalidated_reason`: `draft_changed`, `envelope_sent` or `envelope_closed`).
- **What is approved is what was asked.** The request pins `content_sha256`, a digest of the
  draft's title, documents, recipients, values, contract and settings. Any edit to the draft
  invalidates it; edit first, then ask.
- **Once.** While a request is pending, `send` answers `202` with that request rather than making
  another. The same `Idempotency-Key` replays the first `202`.
- **Expiry.** Undecided, it lapses after `esign.agents.send_request_ttl_hours` (seven days by
  default) and reads `expired` from that moment.

A service credential sends over REST as its scopes allow; it asks only through MCP
([mcp-v1.md](mcp-v1.md#asking-to-send)).

### Resending an invitation

```http
POST /api/v1/envelopes/01J.../recipients/01J.../resend
```

The recipient's id is `recipients[].id` on the envelope. For a recipient being waited on, on a
`sent` or `in_progress` envelope: a fresh invitation goes out and the link sent before stops
working, exactly as **Resend invitation** in the application. `200` with the envelope.
`409 conflict` with `details.reason` `not_open` (the envelope is not out for signature) or
`not_waiting` (the recipient has finished, only receives a copy, or their stage has not come);
`429 too_many_requests` with `details.reason` `too_soon` and `details.retry_after_seconds`
inside `esign.signing.resend_cooldown_minutes` of their last invitation or reminder. A recipient
not on this envelope is `404`.

A credential's send, cancel and resend are recorded in the workspace's audit trail with the
credential as the actor.

### Values

Every field of the schema, in schema order. A field nobody has completed is present with
`value: null`; omitting it would be indistinguishable from a field the schema does not have.

`signature` and `initials` are **described** rather than dumped:

```json
{
  "field_id": "buyer_signature",
  "type": "signature",
  "value": null,
  "signature": { "type": "image/png", "sha256": "…", "bytes": 68 }
}
```

That is enough to confirm a mark exists and to verify a copy you fetched deliberately.
`?include=images` adds `signature.data`, the captured value verbatim. The default withholds it
because a signature image returned unasked ends up in your request logs, your proxy caches, and
your error reports — and because an envelope carries one per signer.

The digest is over the **decoded** image bytes, so it is comparable with anything else that
hashed the same PNG.

`signing_date` has `source: "service"`: it is derived from the owning recipient's attestation
and is never submitted by anyone.

### Artifacts

Two refusals, and they mean different things:

- **`409 not_completed`** — a statement about the envelope. Nobody has finished signing, or
  finalization failed and is visibly failed rather than quietly complete.
- **`501 unsupported`** — a statement about this build. The envelope *has* completed, and no
  artifact was published for it, so the bytes this API promises do not exist anywhere.

Neither is ever a `200` with an empty list, which would tell you a completed agreement has no
PDF. The seam is `App\Domain\Integration\Native\ArtifactLocator`; it is bound to
`FinalizedArtifactLocator`, which reads the `artifacts` table, and only rows with
`published_at` are eligible. A row without it names bytes that were written and that no
completion has been asserted over, so it is invisible here rather than filtered later.

A completed envelope publishes three artifacts: `executed_pdf`, `completion_report` and
`evidence_json`. An envelope over a document set also publishes one `executed_document` per
member, its own sealed copy, carrying the member's `document_position`. `sha256` on each is the digest finalization computed and then re-read through
the storage adapter before writing the row — a recorded fact, never a fresh measurement of
whatever is on the disk today, which is what makes it worth comparing against the completion
event.

Bytes stream through the application. There is no presigned URL on this API, on any storage
driver ([docs/BLOB_STORAGE.md](../BLOB_STORAGE.md)); the [download links](#download-links)
below are this application's own signed routes, and stream the same way. `X-Artifact-Sha256` carries the digest
recorded at finalization, so you can verify the transfer without a second request.

### The evidence bundle

`GET /envelopes/{envelope}/evidence-bundle` returns everything
[docs/HANDOFF.md](../HANDOFF.md) §8 requires in an export, as one zip: the original upload,
the reviewed revision, the executed PDF, the machine-readable evidence document, the
human-readable completion report, the seal certificate chain, the validation report, and
`manifest.json`.

The manifest is why this is a route rather than eight downloads. It lists every member with
its SHA-256 and **a sentence saying what that digest covers**; a zip of seven files with no
statement of which digest belongs to which object is a pile of bytes, and an inventory the
reader assembled themselves is not evidence of anything.

It is deliberately **not signed**. Signing it with the same seal key would add no independent
assurance — a party who does not trust this application's copy of the evidence has no reason
to trust its signature over its own list of that evidence. The seal that matters is inside
the executed PDF, and the manifest says so.

Same scope as any other read of the agreement, and the same two refusals: `409 not_completed`
before the envelope completes, `501` if it completed and nothing was published.

### Download links

`GET /envelopes/{envelope}/download-links` is for the one case the routes above cannot serve:
handing a file to someone who holds no credential, such as the person an agent is working for
through the [MCP endpoint](mcp-v1.md). Everything else should download with its own credential.

```json
{
  "expires_at": "2026-12-07T10:15:00+00:00",
  "links": [
    {
      "kind": "executed_pdf",
      "artifact_id": "01JF...",
      "document_position": null,
      "filename": "synthetic-nda-executed.pdf",
      "content_type": "application/pdf",
      "sha256": "9f2c...",
      "bytes": 48213,
      "url": "https://esign.example.com/api/v1/downloads/01JE.../01JF...?expires=...&signature=..."
    },
    { "kind": "evidence_bundle", "artifact_id": null, "sha256": null, "bytes": null, "...": "..." }
  ]
}
```

One link per published artifact, then the evidence bundle. Each `url`:

- is **this application's route**, `GET /api/v1/downloads/{envelope}/{artifact}`, not the
  object store's. The bytes stream through the application exactly as from the authenticated
  routes, with the same headers; no storage path appears anywhere in it;
- works **with no credential**, for fifteen minutes. The expiry is inside the signature, so
  editing it, or the file the link names, makes the link `401 invalid_credential`;
- names **one file of one envelope**. The route resolves both again and applies the same
  refusals, so a link to something that has since gone is `404`.

They are issued only to a credential holding `envelopes:read` for an envelope in its own
workspace, which could fetch the same bytes itself, with the same `409 not_completed` and `501`
refusals as the artifact list. A link outlives the credential it was issued to by at most its
fifteen minutes: treat it like the file.

### Events

The same rows webhook deliveries are built from, oldest first, with a cursor you can persist.
If you cannot accept inbound HTTP, or your receiver was down for an hour, read them here in the
same order. `id` is the event id a receiver deduplicates on, and `payload` is the recorded body
verbatim — never rebuilt from current state, because a payload rebuilt on read would describe
the present rather than the event. The bodies are documented in
[docs/delivery/envelope-events.md](../delivery/envelope-events.md).

### Listing contracts

```http
GET /api/v1/contracts?status=active&counterparty=example.test&limit=50
```

A contract is the agreement a completed envelope executed, followed through the documents that
come after it — amendments, renewals, notices. Every completed envelope becomes a contract
with an `original` instrument shortly after completion; the only other way one is created is
by [importing](#importing-contracts) an agreement executed elsewhere. The `contracts:read`
scope is separate from `envelopes:read` because the two answer different questions. See [docs/contracts/README.md](../contracts/README.md) for the model.

Newest first, cursor-paginated. Each row carries `instrument_count` in place of the history;
`GET /contracts/{id}` adds `instruments`, ordered by `sequence`, each naming the envelope that
executed it in `envelope_id` (`GET /envelopes/{id}` reads it), or, when it was imported, what
was received in `imported_record`. `status` takes one or more
statuses, comma-separated — `pending`, `active`, `expiring`, `expired`, `terminated`,
`no_documents` (every document was moved to another contract) and `superseded` (reserved) — and an unknown one is `422 validation_failed` naming the
alternatives. `reference` matches the workspace's own reference exactly. `counterparty` is a
case-insensitive plain substring of any counterparty's name or address: `%` and `_` in it are
literal.

`expiring_before=YYYY-MM-DD` lists the contracts that need a decision by that date: not yet
ended, and either stopping on or before it (`ends_on`) or with a notice deadline between today
and it. `GET /contracts?expiring_before=2027-01-31` is "what is ending or needs notice this
month".

Status is derived from the terms and the date and never set through the API. Each contract
carries the dates it was derived from, all calendar dates (`YYYY-MM-DD`) or null:
`effective_date`, `current_term_end` (after any automatic renewals), `notice_deadline`,
`terminates_on` and `ends_on` (the day it will stop if nothing else is recorded). `ended_at` is
set once it has expired or been terminated. `GET /contracts/{id}` adds `terms` — each field's
effective value and the `instrument_id` that set it — `term_history`, every entry ever
recorded, oldest first, and each instrument's own `terms`. The rules are in
[docs/contracts/README.md](../contracts/README.md#how-status-is-derived).

A `term_history` entry read from a signed agreement's fields has `source: "field_value"` and
the `source_field_id` it came from; `source` is null for a term recorded any other way.

`flags` lists what about a contract's history needs a person's attention, with the reason, and
`legal_hold` says whether a hold covers the contract and every document in it. Treat a status,
kind, source or flag you do not recognise as informational: the vocabulary grows as the history
does.

An instrument's `source` is `envelope` (signed here), `imported` or `recorded` (a notice given
without a signature), and `source_label` is the label to show for it: "Signed here",
"Imported — not executed here" or "Recorded — not signed". `note` carries the reason given for
a recorded notice.

`GET /contracts/{id}/history` lists every change to the contract, oldest first and
cursor-paginated: `contract_created`, `instrument_attached` (signed here),
`instrument_imported`, `notice_recorded`, `envelope_linked` and `envelope_unlinked` (an
agreement prepared against it), `envelope_link_fell_back`, `terms_changed`,
`terms_not_applied`, `status_changed`, `flags_changed`, `instrument_moved_out`,
`instrument_moved_in`, `legal_hold_placed` and `legal_hold_released`. Each entry has `type`,
`at`, `actor` (`type` and `label`), a one-line `summary`, and `details`. New types may appear.

A `terms_not_applied` entry from signed field values has `details.source: "field_values"` and
`details.skipped`: each term not recorded, with its `term`, `field_id`, a `reason` (`no_value`,
`unreadable`, `field_absent`, `explicit_input` or `refused`) and a `message`. The agreement is
attached all the same.

### Recording contract terms

```http
POST /api/v1/contracts/01J.../instruments/01J.../terms
Content-Type: application/json

{
  "terms": {
    "effective_date": "2026-01-01",
    "term_end": "2026-12-31",
    "auto_renew": true,
    "renewal_term_months": 12,
    "notice_period_days": 60
  },
  "note": "Read from the signed copy, clause 12"
}
```

Terms belong to the instrument that states them; send only the fields that instrument sets.
`term_end: null` records "no fixed end"; leaving a field out leaves it as it was.
`termination_effective_date` is accepted only on a `termination` instrument. `note`, the reason
for the change, is required. Nothing is overwritten: each save appends to the history, and a
value equal to what the instrument already carries is not recorded again.

The response is the contract as `GET /contracts/{id}` returns it, with the status already
recomputed: the change and the new status commit together. A value that is malformed, or terms
that would not make sense together (a term end before the effective date, auto-renew without a
renewal term or a term end), are `422 validation_failed` with `errors` keyed `terms.<field>`. A
contract or instrument outside the credential's workspace is `404`. An instrument moved to another
contract while the request was in flight is `409` with `details.reason` `instrument_moved`:
nothing is recorded, and the terms can be sent again under the contract it is in now.

### Recording a notice

```http
POST /api/v1/contracts/01J.../notices
Content-Type: application/json

{
  "kind": "termination",
  "effective_date": "2026-09-30",
  "given_date": "2026-06-30",
  "reason": "Termination for convenience, letter of 30 June",
  "document": "JVBERi0xLjcK...",
  "file_name": "termination-letter.pdf"
}
```

For a notice given by letter or email rather than signed here. `kind` is `termination`,
`non_renewal_notice` or `notice`; `effective_date` and `reason` are required; `given_date`
defaults to today and places it in the history; the letter is optional, either inline (base64 in
`document`, at most 4.5 MB) or as `document_id`, an upload from `POST /contracts/import/uploads`
whose bytes were PUT (up to 50 MB, used once, keeping the upload's file name), never both. It is
stored byte for byte and read back from the document endpoint. A termination's date becomes
the `termination_effective_date` term, so `terminates_on` and the status change at once; a date
the contract's terms make impossible is `422` and nothing is written. A non-renewal notice stops
an auto-renewing contract at the end of its current term. `201` with `{contract, instrument}`.

### Moving an instrument

```http
POST /api/v1/contracts/01J.../instruments/01J.../move
Content-Type: application/json

{ "to_contract_reference": "MSA-2024-17", "reason": "Filed under the wrong customer" }
```

`to_contract_id` or `to_contract_reference`, exactly one, names a contract in the same
workspace (`422` otherwise), and `reason` is required. The instrument takes the terms it set
with it; both contracts are renumbered in date order and their terms, status and flags worked
out again. `409` with `details.reason` `legal_hold` while either contract is under legal hold
(`details.contract_id` names it), `same_contract`, or `instrument_moved` when someone else moved the
document out of that contract first. A contract left with no documents is kept, flagged
`no_documents`, and its status is `no_documents` until a document is attached or moved back. The
answer is `{move, from, to}`: the move (id, sequences before and after, reason, time) and both
contracts as `GET /contracts/{id}` returns them. A move is never
undone in place; moving it back is another move, and both stay in the history.

### Importing contracts

```http
POST /api/v1/contracts/import
Content-Type: application/json

{
  "kind": "original",
  "executed_date": "2025-01-10",
  "effective_date": "2025-02-01",
  "title": "Services agreement",
  "contract_reference": "SVC-2025-014",
  "counterparties": [{ "name": "Avery Example", "email": "avery@example.test" }],
  "document": "JVBERi0xLjcK...",
  "file_name": "services-agreement.pdf",
  "source_system": "legacy-dms",
  "source_id": "DOC-88121",
  "source_hash": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
  "source_hash_algorithm": "sha256",
  "terms": { "effective_date": "2025-02-01", "term_end": "2026-01-31", "auto_renew": false },
  "note": "Scanned from the signed paper copy"
}
```

An agreement executed somewhere else. The PDF is kept byte for byte, with our SHA-256, and
labelled **"Imported — not executed here"** everywhere: `source: "imported"`,
`source_label`, and `imported_record` on the instrument, which says what was received, where
from, and whether the source's digest matched (`matched`, `mismatched` — imported anyway — or
`unverifiable`). Signatures inside the PDF are never checked (`embedded_signatures:
"not_validated"`). Nothing is preflighted, sealed or stamped, and no envelope is created.

- **Which contract.** An `original` starts one, with `title` (required), `counterparties` and
  an optional `contract_reference` unique in the workspace — or joins one named by
  `contract_id` or `contract_reference` that has no original yet. Any other kind names its
  contract by `contract_id` or `contract_reference`; an unused reference with a `title` starts
  a contract flagged `original_not_on_file`. An original for a contract that has one is
  `409 conflict` with `details.reason: "contract_has_original"`. Another workspace's contract is
  `404`.
- **Order.** `executed_date` places the instrument in the history; an earlier document is
  inserted and later ones renumbered. Orderings that cannot be right raise
  `history_needs_review` on the contract, with the reason, instead of refusing.
- **Terms** are recorded exactly as the terms endpoint records them; terms that do not make
  sense together refuse the whole import.
- **Idempotency.** Keyed on `source_system` and `source_id`, both compared exactly: ids that
  differ only in case are different documents. The same request again answers
  `200` with `outcome: "already_imported"` and writes nothing (a different `note` counts as
  the same request). Different details are `409 import_conflict`; `details.differences` lists
  them. A new import answers `201` with `outcome` `created` or `attached`, the `instrument`, and
  the `contract` as `GET /contracts/{id}` returns it.

`document` is base64 and at most 4.5 MB decoded. Larger documents, up to 50 MB, go
upload-first:

```http
POST /api/v1/contracts/import/uploads
{ "file_name": "services-agreement.pdf", "file_size": 18734211 }

→ 201 { "document_id": "01J...", "upload_url": "https://.../api/v1/contracts/import/uploads/01J...?expires=...&signature=...", "expires_in": 900, "max_bytes": 52428800 }

PUT {upload_url}
Content-Type: application/pdf
<the raw bytes>
```

The PUT carries no credential; the signed URL is the authority and names one upload. Then send
`document_id` in place of `document`. An upload is usable for 24 hours, by one import. If its
stored bytes are no longer there as received, the import is `409 conflict` with
`details.reason: "upload_state"`: upload the file again. Inline or uploaded, the file must
start with `%PDF-` and its content must sniff as a PDF. If the workspace already holds this
PDF and the stored copy no longer matches its digest, the import or the PUT is `409 conflict`
with `details.reason: "stored_document_mismatch"`; the stored copy is left for an operator to
restore.

`GET /contracts/{contract}/instruments/{instrument}/document` streams an imported PDF, or a
recorded notice's letter, back with `X-Document-Sha256`. An instrument signed here is `404` there: its PDF is an artifact of
its envelope. So is one whose bytes retention removed after its contract ended; its record
stays.

#### Manifests

`POST /api/v1/contracts/import/manifests` takes `{"lines": [...]}`, each line the body above
with a `document_id` (inline `document` is refused per line), or CSV with
`Content-Type: text/csv`: a header row of the same names, `terms.<field>` for a term, and
`counterparties` as `Name <email>; Other <other@example.test>`. An unknown column refuses the
manifest. At most 200 lines, imported synchronously.

Lines sharing a `contract_reference` become one contract, with the title and counterparties of
its original (or the first line that gives them), imported in executed-date then
effective-date order. The answer lists every line in manifest order, each with its own
`outcome` — `created`, `attached`, `already_imported`, or `error` with the `{code, message,
details}` the single import would have answered — and a `summary` count. Running the same
manifest again changes nothing.

### Contract webhooks

Five events, delivered to webhook endpoints like any other and each sent once per contract and
period: `esign.contract.expiring`, `esign.contract.notice_deadline`, `esign.contract.renewed`,
`esign.contract.expired` and `esign.contract.terminated`. They are published by the daily status
refresh, or at once when recording terms changes where a contract stands. The payload and the
rules are in [docs/contracts/README.md](../contracts/README.md#webhooks).

### Webhook endpoints

The secret is returned **once**, in the response to `POST` and to `rotate-secret`. Only
ciphertext is stored and there is no route that returns it again. If you sent an
`Idempotency-Key` with that call, replaying it within 24 hours returns the same body — which is
the point of the header, and why that recorded body is encrypted at rest like the secret itself.

`DELETE` **retires** an endpoint: it is disabled, receives nothing further, and comes back with
`enabled: false`. The row is kept because delivery history references it, and a delivery record
naming an endpoint that no longer exists is not a record of anything. A bare `204` would imply
an erasure that does not happen.

Rotation keeps the previous secret verifying for a grace window, during which both secrets sign
every attempt, so a receiver can be reconfigured without dropping an event. `grace_hours: 0`
cuts over immediately — the right value when you are rotating *because* a secret leaked. Send a
**fresh** `Idempotency-Key` for that call, or none: reusing the key from an earlier rotation with
a different `grace_hours` is now a `422 idempotency_key_reused` rather than a replay that looks
like a rotation and is not one.

---

## Honest language

Humans provide electronic signatures and assent; the service seals the finished PDF under its
own certificate. Nothing on this API is a per-signer certificate, and no assurance beyond the
PAdES baselines named in `assurance_level` is claimed. `completed` means a validated final PDF
is durably stored and retrievable — `finalizing` is not completion, and `finalization_failed`
stays visibly failed rather than becoming `completed`.

---

## The contract document

`resources/api/openapi-v1.json` is hand-written and committed, and `GET /api/v1/openapi.json`
serves those same bytes so a tool reading it over HTTP and a tool reading it from the
repository cannot see two different contracts.

It is JSON rather than YAML because there is no YAML parser in this application's runtime, and
adding a production dependency to translate a static file on the way out would be a poor trade
for nicer quoting. It is also the artifact: Redoc, Swagger UI, and client generators read it
straight from the repository without running the application.

Nothing generates it, and nothing has to.
`tests/Feature/Integration/Native/OpenApiContractTest.php` asserts both directions — every
registered `/api/v1` route and method appears in the document, and every operation the document
describes exists in the router — so a route added without a description, or a description left
behind by a deleted route, fails the suite.

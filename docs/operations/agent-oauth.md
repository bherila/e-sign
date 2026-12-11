# Runbook: OAuth for agents (per-person connections)

e-sign can act as an OAuth 2.1 authorization server, so a person can connect a chat client or
another agent to **one of their workspaces** without anyone issuing a shared key. It is on wherever
its signing keys are configured and off where they are not; there is no other installation-wide
switch. Who may connect an agent, and what it may do, is decided in the app, per workspace and per
person. Issue #242, part 3 of #239; the API side is in
[`docs/api/native-v1.md`](../api/native-v1.md#oauth-for-a-persons-agent) and
[`docs/api/mcp-v1.md`](../api/mcp-v1.md#with-oauth-as-a-person).

| | |
|---|---|
| On when | both signing keys are configured |
| Signing keys | `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`, or `storage/oauth-private.key` and `storage/oauth-public.key` |
| Configuration | `bherila-auth.oauth_server` in `config/bherila-auth.php`, `config/passport.php` |
| Code | `app/Domain/Identity/OAuth`, `app/Http/Middleware/AuthenticateApiCaller.php`, `app/Http/Middleware/OAuth`, `app/Providers/AgentOAuthServiceProvider.php` |
| Libraries | [`bherila/auth-laravel`](https://github.com/bherila/auth-laravel)'s agent OAuth preset over [`laravel/passport`](https://laravel.com/docs/passport) |
| Tests | `tests/Feature/Integration/OAuth`, `tests/Unit/Identity/OAuth`, and the `oauth` step of both end-to-end jobs |

Service credentials are unaffected by any of this: they keep working on `/api/v1`, `/api/v1/mcp`
and the compatibility facade whether the OAuth server is on or off.

---

## What a connection is

- **One person, one workspace, one client.** The person picks the workspace on the consent screen;
  it is recorded on the token's own database row and nothing the client sends later can change it.
- **Never more than the person's role.** A connection's scopes are cut down to what the person's
  role in that workspace allows (`App\Domain\Identity\OAuth\AgentScopeCeiling`), on every request.
  Changing the person's role applies to the next call. Removing them from the workspace revokes
  every token and refresh token of theirs bound to it (audited as `agent_tokens_revoked` on
  `identity.member_removed`) and ends each connection for good ([Generations](#generations)):
  rejoining later needs a fresh consent. Disabling the account refuses every call and every new
  consent.
- **One audience.** A token is issued for either the MCP endpoint (`<APP_URL>/api/v1/mcp`, the
  default for a client that does not say) or the REST API (`<APP_URL>/api/v1`) and is refused by
  the other.
- **Listed, and ended, per workspace.** The workspace's **Connected agents** page lists each
  connection with its last use and, for each resource its live access and refresh tokens reach,
  the scopes they carry after the role ceiling: every grant the client still holds, not only the
  latest one issued. The person, or an owner or administrator, can disconnect it there, which
  revokes its tokens for that workspace at once (`identity.agent_connection_disconnected`;
  [workspace-settings.md](workspace-settings.md#connected-agents)) and ends that connection's
  generation, so nothing from before the disconnect is ever issued or accepted again, even after
  the person connects again ([Generations](#generations)). Download links already given to the
  agent are not OAuth credentials and stay valid until they expire, up to 15 minutes.
  A workspace's **MCP access** switch refuses every MCP caller of that workspace without revoking
  anything.
- **Only while the person may connect agents.** Owners and administrators set, for each member,
  whether their agents may connect and whether they may send; each person can narrow their own
  ([workspace-settings.md](workspace-settings.md#agent-permissions)). While connect is off the
  consent screen shows the workspace but will not let it be chosen (a person who may connect to
  none of their workspaces is refused outright), a code already issued is not exchanged, a refresh
  is refused, and a token that somehow survives is answered `401`. Turning it off revokes every
  code, access token and refresh token the person's clients hold for that workspace in the same
  transaction, under the lock on the membership row that every token issue also takes (audited on
  `identity.member_agent_permissions_changed` as `agent_connections_disconnected` and
  `access_tokens_revoked`), and ends the generation of each of the person's connections there, so
  turning connect back on revives nothing: the person consents again. While send is off their agents cannot cancel or resend over MCP
  or REST (`agent_send_disabled`), and asking to send records a send request for a person to
  approve in the app ([send requests](workspace-settings.md#send-requests)).
- **Ended by the identity provider, under provider identity enforcement.** In SSO mode with
  enforcement on, every code and token is stamped at consent with the person's provider subject,
  credential generation and recovery epoch, and a disable, deletion, credential reset, restore or
  grant removal at the provider ends the connection: reads within at most 60 seconds, writes and
  refreshes at once. An unreachable provider fails closed with a retryable `503`
  ([provider-identity.md](provider-identity.md#agent-oauth-tokens)).
- **Audited as the person.** A write records the person as the actor and the client's id and name
  as `oauth_client`.
- **Short-lived.** Access tokens last 15 minutes; refresh tokens 30 days and are rotated on use.
  Expired and revoked rows are purged daily (`passport:purge`), and self-registered clients unused
  for 30 days are deleted with their tokens daily (`bherila-auth:prune-dynamic-clients`), both from
  `routes/console.php`.
- **A refresh token works once.** Presenting one that rotation already consumed, including two
  requests racing with the same token, revokes the whole grant: every token descended from that
  consent, refused with `invalid_grant`, so the agent has to be connected again. Other connections
  of the same person and client are untouched. This is the auth package's refresh-token reuse
  detection (on in its agent preset); its records live in `oauth_refresh_token_families` and
  `oauth_refresh_token_family_members` and are pruned daily past their tokens' expiry
  (`bherila-auth:prune-refresh-token-families`, `routes/console.php`). A family is one chain of
  rotations from one consent; a connection that is disconnected and connected again holds a new
  family, and families are independent of the connection's generation, which is what a
  disconnect, removal or permission change ends.

### Generations

Ending a connection is permanent for everything issued, or about to be issued, before the end
(issue #279). Each connection (one person, one client, one workspace: `agent_connections`) has a
`generation`, a counter that only ever goes up. It is advanced, under the connection row's lock
and in the same transaction that revokes the connection's codes, access tokens and refresh
tokens, by:

- a **disconnect** on the Connected agents page (that one connection);
- the person's **removal** from the workspace (every connection of theirs there; the rows are
  kept as barriers and no longer listed, rather than deleted);
- their agent permissions there turning **connect off** (every connection of theirs there,
  including ones already disconnected, since a consent may be pending on one of those).

The generation a grant belongs to is captured once, when the person approves the consent screen
(`App\Http\Controllers\OAuth\AgentApproveAuthorizationController`, after Passport has validated
the approval against the session, under the membership and connection locks; a first consent
creates the connection row, and nothing else ever does). It is stored on the authorization code
(`agent_connection_generation`), copied to every access and refresh token minted from it, and
kept on the refresh token's own row, so it survives `passport:purge` removing the access token.
A code, an access token and a refresh token are each stored only while their generation is still
the connection's, under its lock; a refresh token is also refused if its new access token was
revoked meanwhile. Every API call compares the access token's generation with the connection's
(`AuthenticateApiCaller`, reason `connection_ended`). So a token request already in flight when a
connection ended (a refresh token consumed, a code validated, a consent approved) issues nothing
afterwards, even once the person has consented again, rejoined or been allowed to connect again:
those start from the new generation. A credential with no generation, or of a connection with no
row, is refused; nothing ever repairs one by reading today's generation. Another client of the
same person, or the same client in another workspace, is a different connection and is
untouched.

`disconnected_at` is what the Connected agents page shows, set by each end and cleared by the next
fresh consent; it is no longer what refuses.

Locks, in the order every path takes them: the auth package's refresh-family lock (only while it
stores a rotated token, before e-sign's code runs; no e-sign revocation path takes it), the
person's membership row (shared while issuing, for update while their permissions change or they
are removed), the connection rows (for update, in id order), then Passport's rows. All of them are
on the application's default database connection: `passport.connection` must stay unset (or name
the same connection), or issuance refuses.

### Rolling out generations

The migration `2026_12_21_000001_add_agent_connection_generations` only adds columns
(`agent_connections.generation`, default 0, and a nullable `agent_connection_generation` on
`oauth_auth_codes`, `oauth_access_tokens` and `oauth_refresh_tokens`), which the previous release
neither reads nor writes. In the same step it stamps generation 0 on the credentials that can still
be attributed to a live connection: unrevoked and unexpired, of a connection that exists and is not
disconnected, and, for an access token (or a refresh token whose access token survives), made no
earlier than the connection's latest consent. Nothing else is stamped, so it stays refused: a
credential a disconnect or removal should already have ended, a refresh token whose connection
record was deleted by a removal under the previous release, and a code from a first consent that
has not been exchanged yet (the person approves again). It never changes a generation or an
existing stamp. It runs once, as a migration; there is no command to run it again, so a credential
the previous release issues after it ran stays unstamped and is refused, and that agent connects
again.

Readiness: the migration has run, and the new release is the only one serving
`/oauth/*` and the API. The cPanel deploy already guarantees this (the old release is in
maintenance and quiesced before `migrate --force`, and the new one is selected after it;
[.github/workflows/README.md](../../.github/workflows/README.md#what-a-deploy-does)). With Docker,
stop the old `esign` web containers before running `esign-migrate`, or turn the OAuth server off
for the window ([Turning it off](#turning-it-off)) and back on once the new containers serve.
Then connect a client and run `whoami`, and check that an agent connected before the deploy still
calls and refreshes.

Rollback: the columns stay (they are additive, and no release runs `migrate:rollback`). The
previous release ignores generations, so it would again let a token request in flight outlast a
disconnect; while it serves, keep the OAuth server off ([Turning it off](#turning-it-off)) and
use service credentials. Credentials it issued carry no generation and are refused once this
release is back, so those agents connect again.

The step-by-step procedure is [oauth-activation.md](oauth-activation.md). It covers the
preflight, the activation order on each profile, the read-only checks afterwards, rollback, and
an evidence record for the release gate.

There is no client secret anywhere: every client registers itself at `POST /oauth/register` as a
public client and proves possession with S256 PKCE. `compat:firma-v1` is not an OAuth scope.

---

## Logs

Every REST request an agent makes and every MCP tool call it makes writes one line with
identifiers only: the request id (also in the response's `X-Request-Id`), the client's id, an
opaque keyed reference to the person (`person_ref`), the connection's public id
(`connection_id`, the id a disconnect is audited under), an opaque keyed reference to the access
token used (`token_ref`), and for a write what the idempotency layer did (`none`, `first`,
`replayed`, `refused`). Never a token, a name, an email address, an idempotency key, arguments or
contents. The fields, and how to use them to diagnose a disconnect race or a repeated write, are
in [native-v1.md](../api/native-v1.md#observability) and
[mcp-v1.md](../api/mcp-v1.md#observability).

`person_ref` and `token_ref` are keyed by a key derived from `APP_KEY`; rotating it changes every
reference from then on, so lines from before and after a rotation do not join on them.
`connection_id` and `request_id` are not keyed and are unaffected.

`connection_id` names the connection (one per person, client and workspace, kept across
refreshes, disconnects and fresh consents), not a refresh-token family: the auth package records
families (one chain of rotations from one consent) in `oauth_refresh_token_families`, and a
connection holds a new one after each fresh consent. A refusal of a token from an ended generation
is logged with reason `connection_ended`.

What the lines cannot say yet:

- **Which refresh-token family a token belongs to.** The family is recorded in the database, not
  on the line; a fresh consent after a disconnect is told apart on the lines by `token_ref` and
  time.
- **A request id from a proxy in front of the application.** Every id is generated here; an
  inbound `X-Request-Id` is ignored, because a client can put anything in it. Honouring one from
  a trusted proxy only would need a trusted-proxy rule of its own.

---

## Turning it on

1. **Provision the signing keys** for the deployment profile (below). They sign every access token,
   and configuring them is what turns the server on.
2. **Rebuild the configuration cache** (`php artisan config:cache`, or restart the containers: the
   Docker entrypoint rebuilds it), since whether the keys are there is read with the rest of the
   configuration.
3. **Check the keys**: `php artisan esign:doctor` (and `/health/ready`) reports `oauth_signing_keys`,
   which fails if a key cannot be read or the two halves do not belong together.
4. **Check discovery** from outside:

   ```sh
   curl -fsS https://esign.example.com/.well-known/oauth-authorization-server
   curl -fsS https://esign.example.com/.well-known/oauth-protected-resource/api/v1/mcp
   ```

   Both answer JSON naming `APP_URL`. If they name another origin, `APP_URL` is wrong.
5. **Connect a client** as yourself ([mcp-v1.md](../api/mcp-v1.md#with-oauth-as-a-person)) and run
   `whoami`.

`APP_URL` must be the public HTTPS origin people use: the issuer, the resources and the redirect
targets are all derived from it.

### Docker

The containers keep nothing on disk between restarts, so the keys go in an env file,
`/etc/esign/oauth.env`, one line each with the newlines written as `\n`:

```sh
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096 -out oauth-private.key
openssl pkey -in oauth-private.key -pubout -out oauth-public.key
printf 'PASSPORT_PRIVATE_KEY="%s"\n' "$(awk '{printf "%s\\n", $0}' oauth-private.key)"
printf 'PASSPORT_PUBLIC_KEY="%s"\n' "$(awk '{printf "%s\\n", $0}' oauth-public.key)"
```

Write the two printed lines to `/etc/esign/oauth.env` (mode `0600`, owned by root), then delete
the two `.key` files (the secret store holds the env file). `docker-compose.prod.example.yml`
gives that file to the `esign` (web) service alone, the way it mounts the seal key into
`esign-worker` alone ([deploy-docker.md](deploy-docker.md#oauth-signing-pair-web-role-only)).
Never put the two lines in `/etc/esign/esign.env`, which every role reads. Then recreate the web
role: `docker compose -f docker-compose.prod.example.yml up -d --force-recreate esign`. They are a
**secret** like `APP_KEY`, and unrelated to the seal key in `/etc/esign/keys`.

Only the web role issues and checks tokens, so it is the only one that needs the pair. The worker,
the scheduler and the release step run with the server off in their own configuration, which
changes nothing they do: no job or scheduled command issues, verifies or revokes a token by its
signature, and the daily `passport:purge`, `bherila-auth:prune-dynamic-clients` and
`bherila-auth:prune-refresh-token-families` read and delete database rows without either key
(`tests/Feature/Integration/OAuth/OAuthBookkeepingWithoutKeysTest.php`). Read the
`oauth_signing_keys` probe from the web role (`/health/ready`); run in another role,
`esign:doctor` reports "Agent OAuth is off" there, which is true of that container.

### cPanel / shared hosting

Generate the pair once, into `storage/`, which every release shares:

```sh
php artisan passport:keys
```

It writes `storage/oauth-private.key` (`0600`) and `storage/oauth-public.key`, and refuses to
overwrite an existing pair without `--force`. Leave `PASSPORT_PRIVATE_KEY` and
`PASSPORT_PUBLIC_KEY` unset so the files are used, and rebuild the configuration cache if the
account keeps one. The production deploy does this by itself: the first deploy that finds no keys
generates the pair into the shared `storage/` (`scripts/deploy/verify-candidate.sh`,
[.github/workflows/README.md](../../.github/workflows/README.md#what-a-deploy-does)). Back the
two files up with the deployment's other secrets. The environment-variable form above works here too, if the account prefers to keep every secret in
`.env`.

### CI

Neither end-to-end job uses committed keys. `compose-e2e` generates a pair with `openssl` for each
run and writes it into an env file only the web role reads, as above, and checks that the worker
holds neither half (`scripts/e2e/compose-smoke.sh`); `cpanel-e2e`
runs `php artisan passport:keys` after migrating, as this runbook says
(`scripts/e2e/cpanel-smoke.sh`). Both then connect an MCP client as the bootstrapped owner through
the whole flow (`scripts/e2e/drive.py oauth`). The PHPUnit suite generates a throwaway pair in
memory (`tests/Support/InteractsWithAgentOAuth.php`).

---

## Rotating the keys

Replace both halves together and recreate the web role (Docker: rewrite `/etc/esign/oauth.env`,
then `up -d --force-recreate esign`) or overwrite with `php artisan passport:keys --force`
(cPanel). Every access token signed by the old key stops verifying at once; clients
refresh, and their refresh tokens (which are not signed with this key) keep working. Nothing
else depends on these keys, so losing them costs people a reconnect and nothing more; back them up
with the rest of the deployment's secrets ([backups.md](backups.md)) all the same.

## Turning it off

Day to day, nothing here is needed: a workspace's owner or administrators decide in the app who
may connect agents and what they may do, and a workspace's **MCP access** switch refuses every MCP
caller of that workspace ([workspace-settings.md](workspace-settings.md#connected-agents)).

To take the whole server down, in an incident say, remove the signing keys from the deployment
(unset both variables, or move the two `storage/oauth-*.key` files out of `storage/`; keep a copy)
and rebuild the configuration. With Docker, move `/etc/esign/oauth.env` out of `/etc/esign` and
recreate the web role (`up -d --force-recreate esign`): the example reads that file only if it
exists. On the production host, also create an empty
`storage/oauth-keys.off` in the shared `storage/`: otherwise the next deploy finds no keys and
generates a new pair, which turns the server back on. Delete the marker and put the keys back to
undo it. Discovery, registration, consent and the token endpoint answer
`404`, every OAuth access token is refused at once, and the API is back to service credentials
only. Tokens already issued stay in the database and work again if the same keys are put back
before they expire (15 minutes for an access token, 30 days for a refresh token).

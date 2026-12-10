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
  `identity.member_removed`). Disabling the account refuses every call and every new consent.
- **One audience.** A token is issued for either the MCP endpoint (`<APP_URL>/api/v1/mcp`, the
  default for a client that does not say) or the REST API (`<APP_URL>/api/v1`) and is refused by
  the other.
- **Listed, and ended, per workspace.** The workspace's **Connected agents** page lists each
  connection with its last use and, for each resource its live access and refresh tokens reach,
  the scopes they carry after the role ceiling: every grant the client still holds, not only the
  latest one issued. The person, or an owner or administrator, can disconnect it there, which
  revokes its tokens for that workspace at once (`identity.agent_connection_disconnected`;
  [workspace-settings.md](workspace-settings.md#connected-agents)). Download links already given
  to the agent stay valid until they expire, up to 15 minutes.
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
  `access_tokens_revoked`). While send is off their agents cannot cancel or resend over MCP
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
  (`bherila-auth:prune-refresh-token-families`, `routes/console.php`).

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

What the lines cannot say yet:

- **Which refresh-token family a token belongs to.** `connection_id` is the closest stable id: one
  per person, client and workspace, kept across refreshes, disconnects and fresh consents. A
  family in the stricter sense (one chain of rotations from one consent) needs the auth package's
  credential lineage (`bherila-auth.oauth_server.revocation.enabled`), which is off here and adds
  tables of its own. Until it is on, a fresh consent after a disconnect is told apart by
  `token_ref` and time, not by a family id.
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

The containers keep nothing on disk between restarts, so the keys go in `/etc/esign/esign.env`,
one line each with the newlines written as `\n`:

```sh
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096 -out oauth-private.key
openssl pkey -in oauth-private.key -pubout -out oauth-public.key
printf 'PASSPORT_PRIVATE_KEY="%s"\n' "$(awk '{printf "%s\\n", $0}' oauth-private.key)"
printf 'PASSPORT_PUBLIC_KEY="%s"\n' "$(awk '{printf "%s\\n", $0}' oauth-public.key)"
```

Append the two printed lines to the env file, then delete the two
`.key` files (the secret store holds the env file). Every role reads the same env file; only the
web role uses the keys. They are a **secret** like `APP_KEY`, and unrelated to the seal key in
`/etc/esign/keys`.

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
run and writes it into the job's env file as above (`scripts/e2e/compose-smoke.sh`); `cpanel-e2e`
runs `php artisan passport:keys` after migrating, as this runbook says
(`scripts/e2e/cpanel-smoke.sh`). Both then connect an MCP client as the bootstrapped owner through
the whole flow (`scripts/e2e/drive.py oauth`). The PHPUnit suite generates a throwaway pair in
memory (`tests/Support/InteractsWithAgentOAuth.php`).

---

## Rotating the keys

Replace both halves together and restart (Docker) or overwrite with `php artisan passport:keys
--force` (cPanel). Every access token signed by the old key stops verifying at once; clients
refresh, and their refresh tokens (which are not signed with this key) keep working. Nothing
else depends on these keys, so losing them costs people a reconnect and nothing more; back them up
with the rest of the deployment's secrets ([backups.md](backups.md)) all the same.

## Turning it off

Day to day, nothing here is needed: a workspace's owner or administrators decide in the app who
may connect agents and what they may do, and a workspace's **MCP access** switch refuses every MCP
caller of that workspace ([workspace-settings.md](workspace-settings.md#connected-agents)).

To take the whole server down, in an incident say, remove the signing keys from the deployment
(unset both variables, or move the two `storage/oauth-*.key` files out of `storage/`; keep a copy)
and rebuild the configuration. On the production host, also create an empty
`storage/oauth-keys.off` in the shared `storage/`: otherwise the next deploy finds no keys and
generates a new pair, which turns the server back on. Delete the marker and put the keys back to
undo it. Discovery, registration, consent and the token endpoint answer
`404`, every OAuth access token is refused at once, and the API is back to service credentials
only. Tokens already issued stay in the database and work again if the same keys are put back
before they expire (15 minutes for an access token, 30 days for a refresh token).

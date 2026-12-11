# Runbook: activating agent OAuth with durable revocation

How to bring a deployment onto the release that makes agent OAuth revocation durable, check it,
roll it back, and write down what happened. It covers two schema changes: refresh-token reuse
detection ([#277](https://github.com/bherila/e-sign/pull/277)) and connection generations
([#279](https://github.com/bherila/e-sign/issues/279), merged as
[#289](https://github.com/bherila/e-sign/pull/289)). It is part A of the deployment-hardening
closeout in [#37](https://github.com/bherila/e-sign/issues/37).

What the features do, and why, is in [agent-oauth.md](agent-oauth.md)
([Generations](agent-oauth.md#generations),
[Rolling out generations](agent-oauth.md#rolling-out-generations)). This runbook is the
procedure. Every step is checked against the code it names; where the code does not do what an
earlier plan assumed, the step says what the code does.

| | |
|---|---|
| Migrations | `2026_12_20_000001_create_oauth_refresh_token_families` (#277), `2026_12_21_000001_add_agent_connection_generations` (#279) |
| First release with generations | commit `2d349cb0c69373d0caf6b063699c6a1ad12cce00` (#289) |
| What enforces generations | The code of that release, from the moment it serves. There is no flag, and no command to run |
| What turns the OAuth server on | Both signing keys configured: `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`, or `storage/oauth-private.key` and `storage/oauth-public.key` (`bherila-auth.oauth_server.enabled`, `config/bherila-auth.php`). Without them every OAuth route answers `404`. On Docker the two variables are in `/etc/esign/oauth.env`, which the web role alone reads |
| Key readiness check | The `oauth_signing_keys` probe, in `/health/ready` and `php artisan esign:doctor` (`OAuthSigningKeysProbe`) |
| Daily jobs | `passport:purge` and `bherila-auth:prune-refresh-token-families` (`routes/console.php`) |
| Tests | `DurableAgentRevocationTest`, `AgentOAuthDisabledTest`, the rest of `tests/Feature/Integration/OAuth` |

Nothing here prints a key, a token, or a credential. Keep it that way in the evidence: see
[step 6](#6-evidence-record).

---

## 1. Preflight

Every command in this step only reads. Run each in the live application directory (cPanel) or
in a container of the release being checked (Docker:
`docker compose -f docker-compose.prod.example.yml exec -T esign <command>`).

### Revision and packages

- **Docker.** The digest that is running, and the commit it was built from:

  ```sh
  docker compose -f docker-compose.prod.example.yml ps --format '{{.Service}} {{.Image}}'
  docker inspect --format '{{ index .Config.Labels "org.opencontainers.image.revision" }}' "$ESIGN_IMAGE"
  ```

  `publish-image.yml` sets the revision label to the commit it built.
- **cPanel.** The deploy workflow deploys the head of `main`. The commit is the run's:
  `gh run list --workflow deploy.yml --limit 5 --json databaseId,headSha,conclusion`.

Then, for that commit:

```sh
git merge-base --is-ancestor 2d349cb0c69373d0caf6b063699c6a1ad12cce00 <commit> && echo has-generations
git show <commit>:composer.lock | sha256sum          # where the repository is checked out
sha256sum composer.lock                              # in the deployment; must be the same
php -r 'require "vendor/autoload.php"; foreach (["bherila/auth-laravel", "laravel/passport"] as $p) { echo $p, " ", Composer\InstalledVersions::getPrettyVersion($p), PHP_EOL; }'
```

The installed versions must be the ones the commit's `composer.lock` names. Reuse detection
needs `bherila/auth-laravel` v0.33.0 or later.

On cPanel, `main` deploys to production on every push while `DEPLOY_ENABLED` is `true`. So the
generations release may already be live. If the commit has generations and
`php artisan migrate:status` shows both migrations as run, activation has already happened:
skip to [step 3](#3-read-only-checks-after-activation) and record what you find.

### Passport's database connection

```sh
php artisan config:show passport.connection
php artisan config:show database.default
```

`passport.connection` must be unset (`null`) or name the default connection. The generations
migration alters Passport's tables on the default connection, and issuing refuses
(`passport.connection must be the application's default database connection for agent OAuth`)
when the two differ (`AgentConnections::assertOneConnection()`). Ask for that key only, never
`config:show passport` as a whole: it would print `PASSPORT_PRIVATE_KEY` when the key is set
in the environment.

### Schema

```sh
php artisan migrate:status
php artisan db:table oauth_refresh_token_families
php artisan db:table oauth_refresh_token_family_members
```

`db:table` exits `1` when the table does not exist. The families migration shipped before the
generations one, so it may already have run while the generations migration is still pending.
Wherever it has run, both tables must exist. **The tables are the check, not the migration
status.** The families migration returns
early, and is still recorded as run, if `oauth_refresh_tokens` did not exist on its connection
when it ran (see [step 5](#5-migration-ordering)). Without the tables, reuse detection is
silently off (`RefreshTokenFamilies::active()`). The daily prune also still succeeds, printing
"nothing to prune". A run migration with missing tables is a release blocker.

Reuse detection is also switched by `OAUTH_REFRESH_TOKEN_REUSE_DETECTION`, which defaults to on:

```sh
php artisan config:show bherila-auth.oauth_server.refresh_token_reuse.enabled   # true
```

### Schedule

```sh
php artisan schedule:list
```

Expect `passport:purge` and `bherila-auth:prune-refresh-token-families`, each daily at 00:00 UTC
(`0 0 * * *`). The list only shows that the release defines them. Whether anything runs
`schedule:run` is the `scheduler` probe (the Docker `esign-scheduler` role, or the cPanel cron
line); it must be `ok`. Both commands succeed with the OAuth server off.

### Keys

**Readiness.** The `oauth_signing_keys` probe loads the pair the way Passport does, signs a probe
value with the private half and verifies it with the public half. It fails on a missing,
unreadable or mismatched key, on a key that is not RSA, on one under 2048 bits, and on a key
file with permissions wider than 600/660. It reports "Agent OAuth is off" when no keys are
configured. Read it from the web role, which is where tokens are issued:

- Docker: `/health/ready`, authorized as [health.md](health.md#authorizing-as-an-operator)
  says, from the `esign` container's port.
- cPanel: `php artisan esign:doctor` (exit `0`), and `/health/ready` as the deploy's
  `verify-live.sh` does.

The message names where the key came from (`PASSPORT_PRIVATE_KEY` or `storage/oauth-private.key`)
and its size, never the key or a path.

**OAuth keys are not the seal key.** The two are unrelated pairs. `PASSPORT_PRIVATE_KEY` may hold
a path instead of a PEM, so check that it does not point at the seal material. Compare the
public halves and record only whether they differ:

```sh
# Docker host: the OAuth public key from its env file, the seal key from its certificate.
grep '^PASSPORT_PUBLIC_KEY=' /etc/esign/oauth.env | cut -d= -f2- | tr -d '"' | sed 's/\\n/\n/g' \
  | openssl pkey -pubin -outform DER | sha256sum
openssl x509 -in /etc/esign/keys/seal.crt -noout -pubkey | openssl pkey -pubin -outform DER | sha256sum

# cPanel: the key files in the shared storage/, and the certificate ESIGN_SEAL_CERTIFICATE_PATH names.
openssl pkey -pubin -in storage/oauth-public.key -outform DER | sha256sum
openssl x509 -in <seal certificate> -noout -pubkey | openssl pkey -pubin -outform DER | sha256sum
```

If `PASSPORT_PUBLIC_KEY` holds a path, read that file instead. Only public halves are read here.

**Role isolation (Docker).** Each key reaches only the role that uses it: the seal private key
`esign-worker` alone, the OAuth pair `esign` (web) alone
([deploy-docker.md](deploy-docker.md#oauth-signing-pair-web-role-only)). The same checks as the
`image` CI job, against the deployment's own Compose file, then inside the running containers:

```sh
docker compose -f docker-compose.prod.example.yml --profile release config --format json \
  | jq -e '[.services | to_entries[] | select(any(.value.volumes[]?; .source == "/etc/esign/keys")) | .key] == ["esign-worker"]'
docker compose -f docker-compose.prod.example.yml --profile release config --format json \
  | jq -e '[.services | to_entries[] | select((.value.environment // {}) | has("PASSPORT_PRIVATE_KEY") or has("PASSPORT_PUBLIC_KEY")) | .key] == ["esign"]'
! grep -q '^PASSPORT_' /etc/esign/esign.env && echo "shared env file: no OAuth pair"
docker compose -f docker-compose.prod.example.yml exec -T esign sh -c 'test ! -e /keys' && echo "web: no /keys"
docker compose -f docker-compose.prod.example.yml exec -T esign-scheduler sh -c 'test ! -e /keys' && echo "scheduler: no /keys"
docker compose -f docker-compose.prod.example.yml exec -T esign-worker sh -c 'test -r /keys/seal.key' && echo "worker: seal key readable"
docker compose -f docker-compose.prod.example.yml exec -T esign-worker sh -c 'test -z "${PASSPORT_PRIVATE_KEY:-}${PASSPORT_PUBLIC_KEY:-}"' && echo "worker: no OAuth pair"
docker compose -f docker-compose.prod.example.yml exec -T esign-scheduler sh -c 'test -z "${PASSPORT_PRIVATE_KEY:-}${PASSPORT_PUBLIC_KEY:-}"' && echo "scheduler: no OAuth pair"
```

Pipe `config` straight into `jq` and do not save it: Compose inlines the env files, keys
included, into its output. The `exec` checks test whether a variable is set and print nothing of
it. If the worker or the scheduler still holds the pair, the deployment predates the split: move
it as [deploy-docker.md](deploy-docker.md#oauth-signing-pair-web-role-only) says before
activating.

Issuing needs only the OAuth pair, and the web role has it from `/etc/esign/oauth.env`. Its
`/health/ready` shows `oauth_signing_keys` as `ok`, and `signing_material` as the worker's
attestation (`ESIGN_SEAL_READINESS=attested`, [deploy-docker.md](deploy-docker.md#seal-readiness)).
Nothing in this runbook needs the pair outside the web role: the migration, the daily jobs and the
queue run without it.

**cPanel.** The profile cannot isolate keys by role: the web process and the cron worker are the
same OS user ([cpanel.md](cpanel.md#key-isolation-on-shared-hosting)). Check what it can show:

- `storage/oauth-private.key` is mode `600` (`stat -c '%a'`; `passport:keys` writes it so).
- The seal key is outside the application directory and the web root.

---

## 2. Activation

Activation is the generations migration followed by the new release serving. What the code
does, which decides the order:

- **The stamping runs once, inside the migration.** There is no backfill command, and no switch
  that turns enforcement on later. The migration adds `agent_connections.generation` (default
  `0`) and a nullable `agent_connection_generation` on `oauth_auth_codes`, `oauth_access_tokens`
  and `oauth_refresh_tokens`. It then stamps generation `0` only on credentials that are
  unrevoked, unexpired, and of a connection whose row exists and is not disconnected. For access
  tokens, and refresh tokens whose access token row survives, it also needs the token to be no
  older than the connection's latest consent. It writes only where no stamp is set and never
  changes a generation. So it cannot revive a revoked credential, or one an end should already
  have stopped.
- **Unstamped means refused, after the cutover and forever.** Nothing ever stamps a credential
  later, or repairs one from today's generation:

  | Credential without a stamp, or whose connection row is missing or at another generation | What happens |
  |---|---|
  | Access token on `/api/v1` or `/api/v1/mcp` | `401` `invalid_credential` with `WWW-Authenticate: Bearer realm="esign", error="invalid_token"` and `resource_metadata`; logged as `OAuth access token authentication failed.` with reason `connection_ended` (`AuthenticateApiCaller`) |
  | Refresh token at `POST /oauth/token` | `400` `invalid_grant` ("The refresh token is invalid."), and the refresh token is not consumed (`WorkspaceBoundRefreshTokenRepository`) |
  | Authorization code at `POST /oauth/token` | `400` `invalid_grant` ("Authorization code has been revoked") (`WorkspaceBoundAuthCodeRepository`) |
  | A token request whose grant was captured at an older generation | `400` `invalid_grant`; nothing is stored (`AgentConnections::issue*()`) |

  The agent recovers by connecting again (a fresh consent), which starts from the connection's
  current generation.
- **Only the web role issues credentials or ends connections.** The token endpoint, the consent
  screen, the Connected agents page, member management, agent permissions and delegated access
  are all HTTP. No queued job and no scheduled command issues a credential or ends a
  connection. `passport:purge`, `bherila-auth:prune-dynamic-clients` and
  `bherila-auth:prune-refresh-token-families` only delete expired, revoked or unused rows. So
  generations need **no special drain of old queue workers or the scheduler**: the release's
  ordinary restart replaces them. What must not happen is the old release's **web** role
  serving after the migration.
- **Why the old web role must stop.** A release without generations, serving after the migration,
  does two things wrong. It issues credentials without a stamp, which the new release refuses,
  so those agents connect again. It also ends connections (disconnects, removals, connect turned
  off) without advancing the generation. While it serves alongside the new release, that reopens
  exactly the race #279 closes. A request the new release holds in flight across an old-release
  disconnect and a fresh consent still finds its generation current, and issues.

So: pause the old release's web role (or the OAuth server) before the migration, and let only the
new release serve afterwards.

**Pausing must also end the requests already running.** Maintenance mode refuses new requests;
it does not stop one the old release is already serving. Such a request, a token request say,
can finish after the migration and leave a credential the migration stamped behind a disconnect
that did not advance the generation. Stopping or recreating a container ends its requests.
Maintenance mode does not, and `quiesce.sh` waits only for Artisan processes. On a host that
keeps serving through PHP-FPM, end the old release's requests before migrating, by one of:

- waiting out the pool's `request_terminate_timeout`, if the host sets one: it is a wall-clock
  limit, after which PHP-FPM kills the request;
- restarting the account's PHP-FPM processes (from the host's panel, or by asking the host),
  which ends every running request;
- confirming from the pool's status page (`pm.status_path`, `?full`) that no request is active.

PHP's `max_execution_time` is not such a bound: on Linux it counts the script's own time, not
time spent waiting on the database or other I/O, so a request blocked there can run past it.
Call this "ending the old requests" below.

### cPanel (the GitHub deploy)

The deploy orders most of this ([.github/workflows/README.md](../../.github/workflows/README.md#what-a-deploy-does)).
It removes the cron gate marker, puts the old release in maintenance (every route answers `503`;
no route is excepted), and waits for its Artisan processes to exit (`quiesce.sh`). Only then does
it run `migrate --force`, `verify-candidate.sh`, and select the new release. It does not wait for
web requests the old release is already serving, so for this deploy turn the OAuth server off
first:

1. Turn it off as in [step 4](#4-rollback) (cPanel): key files and any `PASSPORT_*_KEY` lines
   in `.env` out, `storage/oauth-keys.off` in, `php artisan config:cache` in the serving release.
2. Check that `/.well-known/oauth-authorization-server` answers `404`, then end the old
   requests (above). After that no old-release request can issue a credential or end a connection.
3. Run the deploy.
4. Once the new release is the one selected, put the keys back, delete the marker and rebuild
   the configuration cache ([agent-oauth.md](agent-oauth.md#turning-it-on)).

With OAuth off, the old release's console keeps working; its ends revoke without advancing a
generation, but nothing can be issued to outlast them. Note the deploy run's id and the UTC
times of its migrate step and of selection: they are the pause window.

- **The first deploy that finds no keys generates them** into the shared `storage/` and turns
  the OAuth server on, unless `storage/oauth-keys.off` exists (`verify-candidate.sh`). To bring
  the release up with OAuth off and turn it on later, create the marker before the deploy and
  leave `PASSPORT_*_KEY` out of the server-owned `.env`: keys there turn the server on whatever
  the marker says. Then
  follow [agent-oauth.md](agent-oauth.md#turning-it-on).
- **If the deploy stops after migrating and the previous release comes back up**, that release
  ignores generations. Treat it as a rollback: turn OAuth off ([step 4](#4-rollback)) until a
  release with generations is selected.
- **A manual release-bundle install** has no deploy to do this. Run `php artisan down` in the
  release that is serving, end the old requests (above), migrate with the new one
  ([cpanel.md](cpanel.md#install), step 4), and bring up only the new one (`php artisan up`).

### Docker

[deploy-docker.md](deploy-docker.md#release-steps) runs `esign-migrate` while the previous
containers keep serving. For this release, pause first, one of two ways.

Both start after the release's pull step ([deploy-docker.md](deploy-docker.md#release-steps),
steps 1 and 2).

Stopping or recreating the `esign` container ends the requests it was serving, so neither way
needs a further wait.

**A. Stop the old web role** (agents and people both wait for the migration):

```sh
docker compose -f docker-compose.prod.example.yml stop esign
docker compose -f docker-compose.prod.example.yml --profile release run --rm esign-migrate   # new ESIGN_IMAGE
docker compose -f docker-compose.prod.example.yml up -d esign esign-worker esign-scheduler
```

**B. Turn the OAuth server off for the window** (the console and service credentials keep
working):

1. Move `/etc/esign/oauth.env` out of `/etc/esign` (the secret store keeps it). Recreate the web
   role on the **old** digest:
   `docker compose -f docker-compose.prod.example.yml up -d --force-recreate esign`. The
   entrypoint rebuilds the configuration cache, which is where the switch is read. The example
   reads the file only if it exists, so nothing else needs changing. A deployment that predates
   the split also has the two `PASSPORT_*` lines in `esign.env`: move those out too.
2. Check that `/.well-known/oauth-authorization-server` answers `404`.
3. Set `ESIGN_IMAGE` to the new digest, run `esign-migrate`, and
   `up -d esign esign-worker esign-scheduler`.
4. Once `docker compose ps` shows every `esign` container on the new digest, put
   `/etc/esign/oauth.env` back and `up -d --force-recreate esign` again. Only the web role needs
   recreating: no other role reads the file.

Option B is safe with the old release still serving the console. Its disconnects, removals and
permission changes revoke credentials without advancing a generation. But with OAuth off nothing
can be issued, so no request is in flight to outlast them, and a revoked or purged row stays
refused.

### Right after the migration

Run the stamping counts in [step 3](#3-read-only-checks-after-activation) once, before agents
start refreshing, and record them. They show what the migration adopted and what it left to be
refused.

### Functional check

This step writes: it registers a client and issues tokens. Use a synthetic account and
workspace. Connect a client and run `whoami`
([mcp-v1.md](../api/mcp-v1.md#with-oauth-as-a-person)). Check that an agent connected before the
deploy, and not used during the window, still calls and refreshes. The full client walkthrough,
covering disconnect, reconnect and removal, is
[mcp-v1.md](../api/mcp-v1.md#staging-walk-through). It belongs to a separate record (part B of
the #37 handoff) and is not proven by this runbook.

---

## 3. Read-only checks after activation

None of these changes application data. `/health/ready` writes and deletes one small probe file
on the documents disk; everything else is a read. Run the SQL in the database client
(`php artisan db`, or a read-only account if the deployment has one). Use `UTC_TIMESTAMP()`,
not `NOW()`: the application stores UTC, and a client session may not be on UTC.

1. **Migrations.** `php artisan migrate:status` shows both migrations as run and nothing
   pending. The `database` probe in `/health/ready` is `ok`, not `warn`.
2. **Schema.** `php artisan db:table agent_connections` lists `generation`.
   `db:table oauth_auth_codes`, `oauth_access_tokens` and `oauth_refresh_tokens` each list
   `agent_connection_generation`. The two family tables exist.
3. **Probes.** `/health/ready` (authorized) and, on cPanel, `esign:doctor`. `oauth_signing_keys`
   is `ok` and says the server is on (or off, if you left it off on purpose). `scheduler` and
   `signing_material` are `ok`.
4. **Discovery.** With the server on, `GET /.well-known/oauth-authorization-server` and
   `GET /.well-known/oauth-protected-resource/api/v1/mcp` answer `200` naming `APP_URL`. With it
   off, both answer `404`. Record the status codes, not the bodies.
5. **What the migration stamped.** Live credentials per table, stamped and not:

   ```sql
   SELECT 'auth_codes' AS kind, agent_connection_generation IS NOT NULL AS stamped, COUNT(*) AS live
     FROM oauth_auth_codes WHERE revoked = 0 AND expires_at > UTC_TIMESTAMP() GROUP BY stamped
   UNION ALL
   SELECT 'access_tokens', agent_connection_generation IS NOT NULL AS stamped, COUNT(*)
     FROM oauth_access_tokens WHERE revoked = 0 AND expires_at > UTC_TIMESTAMP() GROUP BY stamped
   UNION ALL
   SELECT 'refresh_tokens', agent_connection_generation IS NOT NULL AS stamped, COUNT(*)
     FROM oauth_refresh_tokens WHERE revoked = 0 AND expires_at > UTC_TIMESTAMP() GROUP BY stamped;
   ```

   Unstamped live rows are expected right after the migration. They come from connections
   already disconnected, connection rows a removal deleted under the previous release, and codes
   from first consents not yet exchanged. Each is refused; none is a fault.
6. **Nothing unstamped since activation.** Every access token the new release stores carries a
   stamp, so this must be `0`. Anything else means a release without generations issued after
   the cutover:

   ```sql
   SELECT COUNT(*) FROM oauth_access_tokens
    WHERE agent_connection_generation IS NULL AND created_at >= '<activation time, UTC>';
   ```

7. **Connections.**

   ```sql
   SELECT COUNT(*) AS connections,
          SUM(disconnected_at IS NOT NULL) AS disconnected,
          SUM(generation > 0) AS ended_since_activation
     FROM agent_connections;
   ```

   Every connection starts at generation `0` when the migration runs, so `generation > 0` counts
   connections ended since then.
8. **Refusals.** Over the first day, count log lines `OAuth access token authentication failed.`
   with reason `connection_ended`. Expect a few, from agents whose credentials were left
   unstamped. They stop once those agents connect again.
9. **The daily jobs ran.** After the first 00:00 UTC following activation, both must be `0`.
   `passport:purge` keeps expired rows 168 hours, and the family prune removes entries past
   their token's expiry:

   ```sql
   SELECT COUNT(*) FROM oauth_refresh_tokens
    WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 192 HOUR;
   SELECT COUNT(*) FROM oauth_refresh_token_family_members
    WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 25 HOUR;
   ```

---

## 4. Rollback

**The schema stays.** Both migrations only add, and the previous release runs against them
unchanged. No release runs `migrate:rollback` against production (`AGENTS.md`, Database safety).
For the generations migration it would be harmful, not just unnecessary. Its `down()` drops every
counter and stamp, and running `up()` again would re-stamp from the rows as they are then. A
credential that outlived an earlier end without being revoked, which only the generation check
was refusing, could meet every condition and be adopted.

**A release without generations must not serve OAuth.** It would again let a token request in
flight outlast a disconnect, a removal or connect being turned off. Turn the OAuth server off
**before** that release serves, and keep it off until a release with generations is the only
one serving:

- **Docker.** Move `/etc/esign/oauth.env` out of `/etc/esign` (keep it in the secret store), and
  any `PASSPORT_*` lines left in `/etc/esign/esign.env` from before the split. Then set
  `ESIGN_IMAGE` back and `up -d esign esign-worker esign-scheduler`
  ([deploy-docker.md](deploy-docker.md#rollback)). The web container starts without the keys, so
  the old release never serves OAuth.
- **cPanel.** Take both places the keys can come from away, because the server is on when
  either holds a pair (`config/bherila-auth.php`):
  - Move `storage/oauth-private.key` and `storage/oauth-public.key` out of the shared `storage/`
    (keep a copy).
  - If the server-owned `.env` sets `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`, remove both
    lines from it (keep them in the secret store), and from the `.env` of the release that will
    serve. The marker below does not switch the server off; it only stops a deploy from making
    a new pair.

  Then create an empty `storage/oauth-keys.off`. Without the marker the next deploy would find
  no keys, generate a new pair and turn the server back on. Then rebuild the configuration cache
  of the release that serves (`php artisan config:cache`; a deploy does this itself). The marker is honoured by every release since the server became switched by
  its keys (#251). A release older than that has its own switch, which is off unless set; leave
  it off.

Then check, read-only:

- `/.well-known/oauth-authorization-server` and `/.well-known/oauth-protected-resource/api/v1/mcp`
  answer `404`.
- `oauth_signing_keys` reports "Agent OAuth is off".
- A service credential still works, for example `GET /api/v1/me` with an `esk_` credential.

What off means is checked against the code and pinned by `AgentOAuthDisabledTest`. Every route
in `routes/oauth.php` answers `404` `{"error":"not_found"}`: discovery, registration, consent
and the token endpoint all sit behind the auth package's `EnsureOAuthServerEnabled`. A bearer
token that is not `esk_…` is treated as an unknown service credential and answered `401`
`invalid_credential`. Service credentials work exactly as before on `/api/v1`, `/api/v1/mcp` and
the compatibility facade.

While the previous release serves with OAuth off, its console still ends connections. Those ends
revoke credentials without advancing a generation. With nothing issuable, no request can outlast
them, and the revoked or purged rows stay refused after the return.

**Coming back.** Deploy a release with generations as in [step 2](#2-activation). Put the keys
back, as files or as `.env` lines (and delete `storage/oauth-keys.off`), only once it is the only release serving, then run
[step 3](#3-read-only-checks-after-activation). The migration does not run again. Credentials
stamped before the rollback work again if they have not expired (15 minutes for an access
token, 30 days for a refresh token).

---

## 5. Migration ordering

- `2026_12_20_000001_create_oauth_refresh_token_families` is the auth package's
  `2026_12_07_000000_create_oauth_refresh_token_families`, dated after this application's own
  Passport tables (`2026_12_14_*`). Under the package's date it would sort before
  `oauth_refresh_tokens` exists, return early on a fresh database, and be recorded as run with
  nothing created. **Do not rename it back, edit it, or `vendor:publish` the package's copy
  beside it** (`AGENTS.md`: never edit a migration that has merged).
- `2026_12_21_000001_add_agent_connection_generations` comes after it and uses the default
  connection. That is one more reason `passport.connection` must stay unset.
- If the preflight finds the family migration recorded as run but its tables missing, stop. The
  fix is a new forward migration, reviewed like any other, not a rename and not a hand edit of
  the `migrations` table.

---

## 6. Evidence record

The record of an activation on a real deployment. It is the evidence
[release-gates.md](../security/release-gates.md#deployment-hardening-evidence-per-exit-criterion)
points to for durable OAuth revocation. Write it in a form that can be published:

| Field | What to write |
|---|---|
| Deployment | Profile (Docker or cPanel) and environment (staging or production). No hostnames |
| Application | The commit before and after; the image digest (Docker) or the deploy run id (cPanel) |
| Packages | `bherila/auth-laravel` and `laravel/passport` versions installed; whether `composer.lock` matched the commit (yes/no) |
| Passport connection | Unset or the default (yes/no) |
| Preflight schema | `migrate:status` exit code; whether each family table existed (yes/no); whether the generations migration was pending or already run |
| Schedule | Both daily jobs listed (yes/no); `scheduler` probe status |
| Keys | `oauth_signing_keys` status and message (key size and source name only); OAuth and seal public keys differ (yes/no); role isolation checks (Docker: each command's exit code; cPanel: key file mode, and "not isolatable") |
| Pause | How issuing was paused (deploy maintenance, web role stopped, or OAuth off), with start and end times in UTC |
| Migration | Start and end times in UTC; exit code |
| Stamping | Check 5 per table: live stamped and live unstamped, right after the migration |
| After activation | Check 6 (unstamped access tokens since activation; must be `0`); check 7 counts; check 8 refusal count for the first day; discovery status codes; the functional check's result (pass/fail) |
| Daily jobs | Check 9 counts, with the date they were taken |
| Rollback | Not needed, or what was done: how OAuth was turned off, the discovery `404` and the service-credential check |
| Findings | Anything unexpected, and how it was resolved |
| By hand | Every step that was not in this runbook |

Leave out keys and their fingerprints, tokens, token, code and client identifiers, people's
names and addresses, user and workspace identifiers, hostnames, database names, paths and
account details. Counts, times, exit codes, statuses and commits are enough.

## Related

- [agent-oauth.md](agent-oauth.md): what a connection, a generation and a refresh-token family
  are, and turning the server on and off.
- [deploy-docker.md](deploy-docker.md) and [cpanel.md](cpanel.md): the two deployment profiles.
- [health.md](health.md): `/health/ready` and its probes.
- [release-gates.md](../security/release-gates.md#deployment-hardening-evidence-per-exit-criterion):
  the deployment-hardening evidence table.

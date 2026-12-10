# GitHub Actions

- `ci.yml`: the pull-request gate (see [docs/operations/ci.md](../../docs/operations/ci.md)).
- `deploy.yml`: on every push to `main`, runs the suite, then deploys to production, a dedicated
  account on a plain Linux host, with the shared deploy action. **Off until the repository opts
  in** (`DEPLOY_ENABLED`).
- `publish-image.yml` and `release-bundle.yml`: publish the Docker image and the release bundle
  for the two supported installation profiles ([DOCKER.md](../../DOCKER.md),
  [docs/operations/cpanel.md](../../docs/operations/cpanel.md)). Neither deploys anything.
- `capacity.yml`: manual only. Runs `scripts/finalization-capacity.php` at the admitted document
  and set ceilings and uploads the results
  ([docs/operations/capacity.md](../../docs/operations/capacity.md)).

## Deploying

`deploy.yml` uses `bherila/shared-cpanel-deployment`, pinned to a commit, with
`host-profile: linux`. The action's README lists every input and what each guard refuses.

### The host

- The application runs from a **dedicated account** that owns nothing but this site. Its home
  holds the stable application directory `e-sign-laravel/` and the deployment control tree
  `.deployments/e-sign-laravel/` (releases, the shared `storage/`, recovery evidence, the lock).
  The seal key pair, the delegated-access key and backups live under `~/.config`, outside both.
- **nginx** terminates TLS (a self-signed origin certificate behind the CDN) and passes only
  `public/index.php` to the account's own **PHP-FPM** pool, which runs as the account with the
  system PHP 8.5 (`/usr/bin/php`). Any other `.php` path returns 404, and `public/.htaccess` is
  ignored.
- nginx runs as its own user and reaches the account's files only through **POSIX ACLs**:
  traversal of the home and the application directory, and read access to `public/`.
- The database is on the host's loopback address. The deploy refuses an `.env` whose `DB_HOST` is
  anything other than `127.0.0.1`.
- Production configuration is a server-owned file, `DEPLOY_ENV_SOURCE`, copied into each release
  as `.env`. It is never stored in GitHub. Settings that depend on the host, such as
  `ESIGN_DOCUMENTS_ISOLATION_PHP_BINARY`, belong there, not in this repository.
- The **scheduler and bounded queue worker** (`schedule:run` and `esign:queue:work-bounded`) are
  lines in the account's own crontab, installed with the host. Each calls a host wrapper that does
  nothing unless the cron gate marker exists.

### What a deploy does

1. Uploads a candidate release beside the live one (`atomic`, `stable-directory`: the
   application path stays a real directory, and `storage/` is shared by every release).
2. Removes the cron gate marker, puts the old release in maintenance, and runs
   `scripts/deploy/quiesce.sh`, which waits for the old release's Artisan processes (the bounded
   worker, scheduled and ad-hoc commands) to exit.
3. Installs `.env`, checks the required keys and `env-assert`, runs `migrate --force`, and caches
   config (Artisan under a 1G memory limit). `scripts/deploy/verify-candidate.sh` then refuses a
   candidate whose configuration disagrees with a recorded provider identity cutover
   ([provider-identity.md](../../docs/operations/provider-identity.md)). The first deploy that
   finds no agent OAuth signing keys (neither `storage/oauth-*.key` nor the key variables in
   `.env`) generates the pair into the shared `storage/` and caches the config again, which turns
   agent OAuth on ([agent-oauth.md](../../docs/operations/agent-oauth.md)); no deploy replaces an
   existing pair, half a pair stops the deploy, and an `storage/oauth-keys.off` marker keeps it
   from generating one.
4. Selects the candidate, then runs `scripts/deploy/grant-web-server-read.sh` while still in
   maintenance: a release renamed into place carries none of nginx's ACLs, and without them nginx
   cannot stat `public/index.php` and every request fails.
5. Brings the release up, puts the cron gate marker back exactly as it was, and checks `/up` on
   the host's own nginx over loopback (`origin-url`, `https://127.0.0.1`, with the site's name as
   Host and TLS SNI), not through the CDN. The action skips certificate verification for that
   loopback request only. Its temporary web PHP probe is off (`verify-web-php: false`) because
   the vhost executes only `index.php`.
6. Runs `scripts/deploy/verify-live.sh`: `esign:doctor` on the host (retried for two minutes, so
   a new install's first scheduler heartbeat can land), then `/health/ready` over the same
   loopback origin, which must report `document_isolation` as `ok` from the web handler.

A failure before selection leaves the old release serving. A failed migration or live
verification leaves the release in maintenance (`failure-policy: maintenance`), because old code
against a half-migrated schema is worse than a maintenance page. Migrations therefore have to be
safe under the release they replace: add defaulted columns; drop or rename only in a later
release. To finish an interrupted deploy, set `ATOMIC_RECOVERY_RELEASE_ID` to the release id the
failed run printed, and clear it afterwards.

### The cron gate marker

The account crontab holds two lines, tagged `# JOB:e-sign-laravel-scheduler` and
`# JOB:e-sign-laravel-queue-worker`, each calling a host wrapper that runs `schedule:run` or
`esign:queue:work-bounded` only while `~/.config/esign/cron-enabled` exists. The deploy never
writes the crontab (`install-cron: false`); it controls cron only through that marker
(`cron-gate-file`):

- **Pause:** the marker is removed before quiescing.
- **Restore:** after a healthy `up`, the exact file removed is put back. An absent marker is
  never created: if cron was turned off before the deploy, it stays off, and `esign:doctor`'s
  scheduler heartbeat check fails the deploy's verification once the heartbeat is stale. Create
  the marker before the first deploy.
- **Recovery:** a failure that leaves the release in maintenance keeps the marker removed and
  saves it under `.deployments/e-sign-laravel/recovery/`.

To stop background work by hand (scheduler and queue worker), remove the marker; to resume,
recreate it. Never also add deployment-style cron lines: each job would then run twice.

### One-time setup

1. Prepare the host: the account, its PHP-FPM pool and nginx vhost, the database, the
   server-owned env file named by `DEPLOY_ENV_SOURCE`, the seal key material, the crontab wrapper
   lines and the cron gate marker. The deploy never creates `.env` secrets.
2. Generate a dedicated Ed25519 key for this account alone
   (`ssh-keygen -t ed25519 -C deploy@example.test -f deploy_key`) and add its public half to the
   account's `~/.ssh/authorized_keys`. The host's SSH port must accept connections from
   GitHub-hosted runners.
3. Create a GitHub Environment named `prod`. Under **Deployment branches and tags** choose
   **Selected branches and tags** and add `main`, so a branch that edits its own copy of the
   workflow cannot reach the secrets below.
4. Add the secrets and variables below, then set `DEPLOY_ENABLED` to `true`.

### Secrets (environment `prod`)

| Secret | Value |
|---|---|
| `SSH_HOST` | The host's SSH address, e.g. `host.example.test`. |
| `SSH_USERNAME` | The **dedicated application account**, never a shared or administrative login: every write and check runs as this user and relies on its home layout. |
| `ESIGN_PRODUCTION_SSH_KEY` | The private half of the dedicated deploy key above, authorized for that account alone. Deliberately not `SSH_PRIVATE_KEY`, so a key left from a previous host cannot authenticate: the deploy fails before connecting until this is set. Delete `SSH_PRIVATE_KEY` once it is. |
| `SSH_KNOWN_HOSTS` | The host's pinned key lines (`ssh-keyscan -H host.example.test`, run from a trusted network, or copied from the host's own `/etc/ssh/ssh_host_*_key.pub`). Host keys are never trusted on first use. |

### Variables (repository or environment)

| Variable | Required | Value |
|---|---|---|
| `DEPLOY_ENABLED` | yes | `true` to deploy. Anything else skips the deploy job. |
| `SITE_URL` | yes | The site's public `https://` URL, e.g. `https://esign.example.test`. `APP_URL` and the Host and TLS name of the loopback checks use it. |
| `DEPLOY_ENV_SOURCE` | yes | A file under the account home, `.config/esign/deployment.env` (mode 600), installed as `.env` on every deploy. Edit this file, not the release's `.env`, which the next deploy replaces. |
| `ATOMIC_INITIAL_LIVE_COMMIT` | no | Only when converting an in-place deployment that has no `.deploy-release` marker: the exact commit currently live. Leave it empty for a new site. |
| `ATOMIC_RECOVERY_RELEASE_ID` | no | Only to finish an interrupted deploy: the release id the failed run printed. Clear it afterwards. |

The application directory is fixed in the workflow (`deploy-dir: e-sign-laravel`) because the
host hooks check it. `WEBROOT_SYMLINK` is not used on this host.

### Required `.env` keys

The deploy fails before migrating unless the server's `.env` has non-empty values for `APP_KEY`,
`APP_ENV`, `APP_URL`, the `DB_*` connection, `MAIL_MAILER`, `MAIL_FROM_ADDRESS`, the sign-in
client (`OAUTH_PROVIDER`, `OAUTH_PROVIDER_URL`, `OAUTH_CLIENT_ID`, `OAUTH_CLIENT_SECRET`), the seal
(`ESIGN_SEAL_KEY_ID`, `ESIGN_SEAL_CERTIFICATE_PATH`, `ESIGN_SEAL_PRIVATE_KEY_PATH`) and
`ESIGN_HEALTH_TOKEN` (which `verify-live.sh` needs to read `/health/ready`), and unless
`DB_HOST=127.0.0.1`. It sets `APP_ENV=production`, `APP_DEBUG=false` and `APP_URL` itself. Edit
`required-env-keys` and `env-assert` in `deploy.yml` when the application's needs differ.

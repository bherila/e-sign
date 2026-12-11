# Runbook: Docker release and deployment

This repository publishes the `production` image to GHCR (`.github/workflows/publish-image.yml`)
and stops there. It never deploys the image to a host. This runbook is written for the
**consumer's** deploy pipeline: the steps it performs, the contract of the environment file and
key directory it must provide, and how it rolls back. See `docker-compose.prod.example.yml` for
the shape those steps assume, and `DOCKER.md` for how this repository builds and publishes the
image in the first place.

## Release steps

Performed by the consumer's pipeline on every staging (push to `main`) and production (GitHub
Release) deploy, the same way it already refreshes its other service images:

1. **Resolve and pin the digest.** Read the digest from the publish-image.yml run summary (or
   `docker buildx imagetools inspect ghcr.io/bherila/e-sign:<tag>`) and set `ESIGN_IMAGE` to
   `ghcr.io/bherila/e-sign@sha256:...`. Never deploy a mutable tag (`:main`, `:latest`) directly;
   resolve it to a digest once and record that digest as the release artifact.
   Before deploying it, verify that this repository's publish workflow built it:
   `gh attestation verify oci://ghcr.io/bherila/e-sign@sha256:... -R bherila/e-sign`
   (DOCKER.md, "Provenance and SBOM"). A digest that fails is not deployed.
2. **Pull.** `docker compose -f docker-compose.prod.example.yml pull` (or the pipeline's
   equivalent) fetches the new digest for all four service definitions before anything restarts.
3. **Migrate.** Run the one-shot release job to completion before touching the long-running
   services:
   ```bash
   docker compose -f docker-compose.prod.example.yml --profile release run --rm esign-migrate
   ```
   This runs the image's `release` role once: `php artisan migrate --force`, then
   `php artisan bherila-auth:provider-identity-cutover check`. It must complete successfully
   before step 4; a failed migration aborts the release and the previous containers keep
   running unchanged. The check passes while no provider identity cutover is recorded; once one
   is, it fails when `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED` is off or the identity provider
   client is incomplete, because that release would answer every protected request 503
   ([provider-identity.md](provider-identity.md)). A pipeline that copied an older
   `esign-migrate` (`command: ["artisan", "migrate", "--force"]`) must switch to
   `command: ["release"]` or run the check itself after migrating.
   Deploying the first release with agent connection generations (#279) is the exception to
   migrating while the previous containers serve. Stop the old `esign` role, or turn agent OAuth
   off, before this step ([oauth-activation.md](oauth-activation.md#docker)).
4. **Restart.** Recreate `esign`, `esign-worker`, and `esign-scheduler` on the new digest:
   ```bash
   docker compose -f docker-compose.prod.example.yml up -d esign esign-worker esign-scheduler
   ```
5. **Wait for liveness, then readiness.** Poll `GET /up` on the web container until it answers
   200 (this is the same liveness check the image's `HEALTHCHECK` uses internally), then poll
   `GET /health/ready` — authorized, per `docs/operations/health.md` — until its body reports
   `"status": "ok"`. A `"degraded"` status is not a release blocker by itself but should be
   investigated; a `"fail"` status (or the endpoint never reaching `ok`/`degraded` within a
   reasonable window) means the release did not succeed and should be rolled back.

Nothing above runs automatically inside the image or the compose file: no container migrates
itself, and no container restarts another. Each step is invoked by the pipeline, in order, so
concurrent replicas never race on a migration and a bad migration never reaches production
traffic silently.

## Environment file contract (`/etc/esign/esign.env`)

One `env_file` shared by `esign`, `esign-worker`, `esign-scheduler`, and `esign-migrate` (see
`docker-compose.prod.example.yml`). Every variable below is one the application actually reads
in the Docker profile; it mirrors `.env.example`, minus the local-development-only defaults.
**Secret** means: generate it once per environment, never log it, never commit it, and rotate it
independently of code deploys.

### App identity

| Variable | Notes |
|---|---|
| `APP_NAME` | Display name. |
| `APP_ENV` | `production`. Controls whether the entrypoint builds config/route/view caches. |
| `APP_KEY` | **Secret.** `php artisan key:generate --show`, generated once per environment. Never regenerate against a populated database — see `.env.example`. Not a signing key. |
| `APP_DEBUG` | `false`. `true` leaks stack traces to responses. |
| `APP_URL` | Public base URL, used for absolute links (invitations, webhooks). |
| `APP_LOCALE`, `APP_FALLBACK_LOCALE` | Defaults are fine unless localizing. |
| `APP_MAINTENANCE_DRIVER` | `file` (default) is fine; the image has no Redis. |

### Logging

| Variable | Notes |
|---|---|
| `LOG_CHANNEL` | `stderr` in containers — the platform's log collector reads container stdout/stderr, not a file inside a read-only filesystem. |
| `LOG_LEVEL` | `info` or `warning` in production. |

### Database (MySQL 8 / MariaDB)

| Variable | Notes |
|---|---|
| `DB_CONNECTION` | `mysql`. |
| `DB_HOST`, `DB_PORT` | The host's existing MySQL/MariaDB server, reused across instances — never share schemas between them. |
| `DB_DATABASE`, `DB_USERNAME` | Dedicated database and user for this instance. |
| `DB_PASSWORD` | **Secret.** |

### Session, queue, cache

| Variable | Notes |
|---|---|
| `SESSION_DRIVER` | `database`. |
| `SESSION_LIFETIME`, `SESSION_ENCRYPT`, `SESSION_PATH` | Defaults are fine. |
| `SESSION_DOMAIN` | `null` — never a shared parent domain; see `AGENTS.md`. |
| `SESSION_COOKIE` | Distinct per instance if multiple eSign instances share a domain. |
| `QUEUE_CONNECTION` | `database`. No Redis in the production path. |
| `ESIGN_WORKER_QUEUES` | Optional. The queues `esign-worker` serves, in priority order. Default: `ESIGN_MAIL_QUEUE` (`mail`), then `ESIGN_WEBHOOK_QUEUE` (`default`), then `default` — every queue the application dispatches to. Set it only to split queues across several workers, and then make sure every queue has one: a queue no worker serves is mail or finalization that silently never runs. Before issue #37 the worker served `default` alone, so mail was never scheduled or sent in a Docker deployment. |
| `CACHE_STORE` | `database`. |

### Storage (documents; never local disk in production)

| Variable | Notes |
|---|---|
| `FILESYSTEM_DISK` | `s3` (any S3-compatible store: Garage, R2, AWS). |
| `AWS_ACCESS_KEY_ID` | **Secret.** Dedicated key for this instance's bucket only. |
| `AWS_SECRET_ACCESS_KEY` | **Secret.** |
| `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_ENDPOINT`, `AWS_USE_PATH_STYLE_ENDPOINT` | Per `docs/BLOB_STORAGE.md`. Garage/R2 have no Object Lock: this is not WORM or legal hold. |

The bucket is one of the four things that need backing up, and it needs a different backup
from the database. See [`backups.md`](backups.md).

### Retention and the restore drill

| Variable | Notes |
|---|---|
| `ESIGN_RETENTION_AUTH_LOGS_DAYS`, `ESIGN_RETENTION_ABANDONED_DRAFTS_DAYS` | Finite defaults (400, 90). Applied only when `esign:retention:run` is invoked. |
| `ESIGN_RETENTION_EXECUTED_DOCUMENTS_DAYS` | **Leave blank.** Blank means executed agreements are never deleted automatically, which is the shipped default; setting it is a reviewed decision. See [`retention.md`](retention.md). |
| `ESIGN_RETENTION_PURGE_GRACE_DAYS` | How long a soft-deleted envelope keeps its bytes (30). |
| `ESIGN_BACKUP_MANIFEST_PATH` | Where `esign:backup:manifest` writes. |
| `ESIGN_RESTORE_DRILL` | **Never `1` here.** Only in the throwaway environment a backup is restored into, where it also makes mail and webhook delivery refuse to send. |

### Mail

| Variable | Notes |
|---|---|
| `MAIL_MAILER` | `hybrid` or `ses` in production; never `log`. |
| `MAILER_DSN` | **Secret.** Brevo API DSN (`brevo+api://KEY@default`) when `hybrid`/`brevo` is in use. |
| `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT` | SMTP relay fallback for `hybrid`. |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | **Secret**, if the SMTP relay requires auth. |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Must be a domain this deployment can actually send as. |

### SSO (optional — omit for standalone local-admin mode)

| Variable | Notes |
|---|---|
| `OAUTH_PROVIDER`, `OAUTH_PROVIDER_URL` | Issuer. |
| `OAUTH_CLIENT_ID` | Per-environment client id. |
| `OAUTH_CLIENT_SECRET` | **Secret.** |
| `OAUTH_REDIRECT_URI` | Optional: defaults to `APP_URL` + `/auth/callback`. Set it only if the provider has a different callback registered. |

### OAuth for agents (optional — off unless set)

| Variable | Notes |
|---|---|
| `PASSPORT_PRIVATE_KEY`, `PASSPORT_PUBLIC_KEY` | **Secret** (the private half). The RSA pair that signs and verifies access tokens, one line each with newlines written as `\n`; generate it as [agent-oauth.md](agent-oauth.md#docker) shows. Setting both is what lets people connect agents to one of their workspaces with OAuth ([agent-oauth.md](agent-oauth.md)); unset, the OAuth server answers nothing. Set them here, not as `passport:keys` files: the containers keep no `storage/` between restarts. Not related to the SSO variables above: those make e-sign a client of an identity provider, this makes it a server for agents. |

### Document sealing — **worker only in principle; every container gets these vars, but only `esign-worker` mounts the files they point at**

| Variable | Notes |
|---|---|
| `ESIGN_SEAL_KEY_ID` | Versioned identifier recorded on every artifact. |
| `ESIGN_SEAL_CERTIFICATE_PATH` | `/keys/seal.crt` — see key directory contract below. |
| `ESIGN_SEAL_PRIVATE_KEY_PATH` | `/keys/seal.key`. |
| `ESIGN_SEAL_PRIVATE_KEY_PASSPHRASE` | **Secret.** Empty if the key is unencrypted (not recommended). |
| `ESIGN_SEAL_CHAIN_PATH` | `/keys/seal-chain.pem`, optional. |
| `ESIGN_SEAL_DIGEST_ALGORITHM` | `sha256`, `sha384`, or `sha512`. |
| `ESIGN_SEAL_RETIRED_KEYS` | Certificates of key versions retired by an earlier rotation, so their artifacts stay verifiable. Blank until the first rotation. Comma-separated `key-id\|certificate-path[\|chain-path]`. **Certificates only.** |
| `ESIGN_SEAL_READINESS` | **`attested` in this layout.** See "Seal readiness" below. |
| `ESIGN_SEAL_READINESS_MAX_AGE_MINUTES` | Optional, default `15`: how old the worker's last check may be before the send gate stops trusting it. |

`esign` and `esign-scheduler` receive these same variables (one shared env file) but never mount
`/keys`, so the paths simply do not resolve there: a non-worker container asked to seal fails,
which cannot happen in the state machine but is a second line of defense. Because the key is not
there, `signing_material` in the web role's `/health/ready` does not try to open it: with
`ESIGN_SEAL_READINESS=attested` it reports the worker's attestation (below), `ok` while that is
fresh and valid and `fail` when it is missing, stale, or reports the material unusable. So
release step 5 holds: a `fail` there means the worker cannot seal, or has not checked yet. Give a
freshly restarted worker a few seconds to record its first check before polling.

#### Seal readiness

Before anybody is invited, the send gate refuses an assurance level the seal material cannot meet:
absent, unreadable, expired, or a key that does not match its certificate (`docs/HANDOFF.md`
section 9). The send happens in `esign`, which has no `/keys`, so it cannot open the material
itself. With `ESIGN_SEAL_READINESS=attested` the worker does: `esign:seal:attest` runs when
`esign-worker` starts and every five minutes on its queue (scheduled by `esign-scheduler`). It
opens the material exactly as sealing would and records, in `seal_readiness_attestations`, the key
id, the certificate's fingerprint and expiry, and for each assurance level either that it is
available or why not. No key material or path is stored.

`esign` sends only on a record for the configured `ESIGN_SEAL_KEY_ID` that is fresh (checked within
`ESIGN_SEAL_READINESS_MAX_AGE_MINUTES`) and whose certificate is still valid. No record, a stale one
(the worker is down, or the scheduler is), or one that names a reason is a refusal that says
which. Leaving the setting at `local` in this layout means every send is refused, because the
web role cannot read the key: that is the failure the Compose end-to-end job found (issue #37).

### RFC 3161 timestamp authority

| Variable | Notes |
|---|---|
| `ESIGN_TSA_URL` | Blank means B-B only. A configured but unreachable TSA is a signing error, never a silent downgrade. |
| `ESIGN_TSA_TIMEOUT` | Seconds. |
| `ESIGN_TSA_ALLOW_PLAINTEXT_HTTP`, `ESIGN_TSA_ALLOW_SHA1_TOKEN` | Leave `false` unless a specific public TSA requires it; see `.env.example`. |

### Health and readiness

| Variable | Notes |
|---|---|
| `ESIGN_HEALTH_TOKEN` | **Secret.** Bearer token an operator/monitor presents for the detailed `/health/ready` body. Blank disables the token path (CIDR allowlist still applies). |
| `ESIGN_HEALTH_ALLOW_CIDRS` | Defaults to loopback only. Widen deliberately for a monitoring agent that is not on the same host. |

### Document isolation

The production image sets `ESIGN_DOCUMENTS_ISOLATION=process` and
`ESIGN_DOCUMENTS_ISOLATION_PHP_BINARY=/usr/local/bin/php`, so no container depends on binary
discovery. Under php-fpm the running executable is the FPM binary, which cannot serve as the child;
the pin names the CLI explicitly. With `process`, a container that cannot start a trusted child
refuses to read documents (and `/health/ready` reports `document_isolation` as `fail`) rather than
silently falling back to in-process reads without the hard memory and time bound. The `image` CI
job starts the production image and asserts `document_isolation` is `ok` through a real FPM request.
Override these in `/etc/esign/esign.env` only deliberately: `auto` accepts the in-process fallback, and
a different binary must be a CLI of the same PHP version with the required extensions. See
`docs/operations/health.md` for the probe.

### Finalization: memory and time

Finalization runs in `esign-worker`, under the image's `memory_limit` of **512M** and the
worker's `--timeout=600`. Measured at the admitted ceilings ([capacity.md](capacity.md)):

| | PHP peak | Fits 512M |
|---|---|---|
| One document at the per-document ceilings (32 MiB, 500 pages) | about 330 MiB | yes, with headroom |
| A set of up to 500 pages, image-heavy, 25 / 50 / 100 MiB | 317 / 492 / 839–841 MiB | yes / barely / **no** |
| A set of up to 500 pages, text-heavy, 50 / 100 MiB | 359–362 / 556–559 MiB | yes / **no** |
| A set of 1,000 / 1,500 / 2,000 pages | 276–418 / 411 / 714 MiB | yes / yes / **no** |

So the shipped worker finalizes single documents at their ceilings and sets up to about 50 MiB
and 1,500 pages. Pages are bounded at admission to match: a set of more than
`ESIGN_DOCUMENTS_MAX_SET_PAGES` (default 1,500) pages is refused before anyone is invited. Bytes
are held only to the 100 MiB set ceiling, so the worker does **not finalize every set the set
ceilings admit**: a set above about 50 MiB runs it out of memory during sealing, after every
signer has signed. The envelope stays `finalizing` while the resume sweep retries it (`finalization_backlog` reports it), and after
`ESIGN_FINALIZATION_MAX_ABANDONED_ATTEMPTS` (default 3) attempts in a row die that way it moves
to `finalization_failed` and the owners are alerted. A follow-up decides between a
larger default, an admission bound on bytes and less allocation; until then, if you need to
finalize sets up to the 100 MiB ceiling, or raise the page limit, give the worker alone a larger
limit and its container the memory for it (a 1G worker finalized up to about 3,000 pages):

- mount one more read-only file into `esign-worker`, for example
  `/etc/esign/php/worker.ini:/usr/local/etc/php/conf.d/zz-worker.ini:ro`, containing
  `memory_limit = 1280M` (it is read after the image's own ini, which sets 512M);
- give `esign-worker` at least **1.5 GiB** of container memory if it has a limit (the example's
  commented `1G` is not enough): the PHP peak plus the document-read child process peaked at
  865–881 MiB of resident memory at the ceilings.

Only the worker needs this; the web role does not finalize. The CI check on the compose file
allows host mounts in `esign-worker` and nowhere else. Time is not the limit: the slowest
measured finalization took 41 seconds against the 600-second timeout. The php.ini
`max_execution_time` of 300 seconds (CPU time, on Linux) is restarted for every job, so it is a
per-job backstop rather than a budget the worker's whole hour shares.

### Evidence export: memory and temporary space

The evidence export (the `evidence-bundle` downloads of the REST API, signed download links and
the agreement page) runs in the **web** container, inside the request. It never holds a member in PHP memory:
each file is streamed from storage into a private staging file (`0600`, in a `0700` directory under
`sys_get_temp_dir()`), hashed on the way, and the ZIP is built from those files
(`App\Domain\Evidence\Finalization\ExportStaging`). What it needs at the configured ceilings:

| | At the ceilings | Where the number comes from |
|---|---|---|
| Largest single document | 32 MiB | `ESIGN_DOCUMENTS_MAX_BYTES` (`config/esign.php` → `documents.max_bytes`) |
| Largest document set | 20 documents, 100 MiB of reviewed revisions, 1,500 pages | `DocumentSet::MAX_DOCUMENTS`, `DocumentSet::MAX_TOTAL_BYTES`, `ESIGN_DOCUMENTS_MAX_SET_PAGES` |
| Export members | about 300 MiB: the reviewed revisions, one executed PDF per set member, and the combined executed PDF (each executed PDF is its revisions plus the completion report); about 400 MiB when normalization keeps a separate original upload per document | `EvidenceExporter` |
| PHP memory (`memory_limit`) | about 1–2 MiB over the request's baseline, independent of the export's size | `tests/Feature/Evidence/EvidenceExportMemoryTest.php` measures 1.2 MB of peak growth exporting 48 MiB of incompressible members; the previous in-memory exporter grew by 101 MB on the same set, about twice the member total, which at the ceilings (600–800 MiB) is over the shipped 512 MB `memory_limit` |
| Temporary space (`/tmp`) | about twice the member total, 600–800 MiB, at the moment the archive is closed: the staged copies plus the archive itself (PDF members barely compress) | The staged copies are removed before the response starts; the archive when the download finishes or the request ends |

`/tmp` is a `tmpfs` in `docker-compose.prod.example.yml`, and tmpfs pages are charged to the
container's memory cgroup. If the web container has a memory limit (the example's commented `1G`),
an export at the ceilings can need most of it for temporary files alone, on top of PHP-FPM's
workers. Either give the web container room for that (about 1 GiB over its normal working set), or
mount a disk-backed volume at `/tmp` instead of the tmpfs. Smaller exports scale down linearly.

## Key directory contract (`/etc/esign/keys`, mounted `:ro` into `esign-worker` only)

CI holds `docker-compose.prod.example.yml` to this (issue #37): the `image` job resolves it with
`docker compose config` and fails unless `/etc/esign/keys` is mounted into `esign-worker` alone,
read-only, no other service mounts anything from the host, every service is read-only with every
capability dropped, and only `esign` publishes a port, on loopback. A copy you adapt is yours to
keep to the same contract.

| File | Env var it satisfies | Permissions |
|---|---|---|
| `seal.crt` | `ESIGN_SEAL_CERTIFICATE_PATH=/keys/seal.crt` | `0440`, owned by `root:<container-gid>` |
| `seal.key` | `ESIGN_SEAL_PRIVATE_KEY_PATH=/keys/seal.key` | `0440`, owned by `root:<container-gid>` |
| `seal-chain.pem` (optional) | `ESIGN_SEAL_CHAIN_PATH=/keys/seal-chain.pem` | `0440`, owned by `root:<container-gid>` |
| `retired/<key-id>.crt` (after a rotation) | one entry of `ESIGN_SEAL_RETIRED_KEYS` | `0440`, owned by `root:<container-gid>` |

A retired generation's **certificate** stays in this directory forever; its **private key**
should be removed from the host once your key policy allows, because verification never needs
it. Deleting a retired certificate is what breaks verification of every document that key
sealed, and `signing_material` fails the moment it happens. Rotation steps are in
[`seal-key-management.md`](seal-key-management.md).

`<container-gid>` is the numeric GID of `www-data` inside the image (`33` on the Debian base
`php:8.5-fpm` uses; confirm with `docker run --rm <image> id -g www-data` after a build, since a
future base-image bump could change it). Mode `0440` with that group ownership means: the
container's `www-data` process can read the file via group membership, root on the host can
still manage it, and no other host account or process can read it at all. The directory itself
should be `0550` for the same reason. Never make these files world-readable, and never `chown`
them to `www-data` by name on the host — the host's `www-data` (if it has one, e.g. from a
locally installed Apache/nginx) is a different account with a different UID/GID than the
container's.

Only `esign-worker` mounts this directory. `esign`, `esign-scheduler`, and `esign-migrate` never
see it — that is the isolation property this deployment shape exists to provide (`AGENTS.md`:
"Signing keys are separate from `APP_KEY`, versioned, and never in source, images, logs, or
document storage"; mounting scope is how "never in images" extends to "never in the wrong
container" at runtime).

## Rollback

Docker deploys roll back by digest, not by re-running a migration backwards:

1. Set `ESIGN_IMAGE` back to the previous release's digest (the pipeline should already have
   this recorded from the prior release's step 1).
2. `docker compose -f docker-compose.prod.example.yml up -d esign esign-worker esign-scheduler`
   recreates the three long-running services on the old digest.
3. **Migrations are not rolled back automatically.** Laravel migrations in this codebase are
   additive by default; a rollback that depends on `php artisan migrate:rollback` against a
   schema newer versions of the code already wrote to is a case-by-case judgment call, not a
   scripted step. If the new release's migration was additive and backward-compatible (the
   common case — see the migration guidance in `AGENTS.md`), the previous image version runs
   unaffected against the new schema and no rollback migration is needed. If it was not, restore
   from the database backup instead of rolling the schema back live.
4. Re-run steps 5 (`/up`, then `/health/ready`) from the release steps above against the rolled-
   back deployment before considering the rollback complete.

Rolling back past the release that added agent connection generations (#279) needs one more step
first: remove the `PASSPORT_*` keys from the env file, so the older release never serves agent
OAuth ([oauth-activation.md](oauth-activation.md#4-rollback)).

## What the shared-hosting (cPanel) profile cannot provide

`docs/HANDOFF.md` §13 documents the cPanel profile as a first-class, supported deployment target
— but the Docker profile's key isolation (`esign-worker` is the only process on the machine that
can ever open the signing key) has no equivalent there. On shared/cPanel hosting, the web
request handler (PHP-FPM under the account's Apache/LSAPI vhost) and the cron-driven queue worker
(`php artisan queue:work` invoked by a cron job) run as **the same OS user**. Restrictive file
permissions (owned by that account, mode `0440` or tighter) keep the key unreadable to other
accounts on the box, but they cannot keep it unreadable to the account's own web-facing PHP
process the way a separate container boundary does — a code-execution bug in the web role on
that host has the same OS-level reach to the key file as the worker role does, because they are
the same principal. There is no second, separately-privileged process to mount the key into
instead: the profile is one shared-hosting account, one filesystem, one user. Document this
limitation to anyone evaluating cPanel for a deployment where key isolation from the web-facing
process is a hard requirement; it is a property of the hosting model, not something a
configuration change on this repository's side can close.

## See also

- `DOCKER.md` — image build, targets, the standalone compose stack this repository runs itself,
  and the reverse-proxy snippet for this profile.
- `docs/operations/health.md` — `/up` vs `/health/ready`, probe semantics, authorization.
- `docker-compose.prod.example.yml` — the compose shape these steps assume.

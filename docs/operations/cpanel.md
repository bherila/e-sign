# Runbook: cPanel / shared-hosting release and deployment

The second of the two supported deployment profiles (`README.md` "Deployment profiles"). No
container runtime, no persistent daemon, no Redis: one shared-hosting account, one PHP-FPM/
LSAPI web vhost, and cron. This runbook is the shared-hosting counterpart to
[`docs/operations/deploy-docker.md`](deploy-docker.md) — read that one first if a side-by-side
comparison of what each profile can and cannot provide is useful; the "What the shared-hosting
(cPanel) profile cannot provide" section there (key isolation) applies here without
qualification and is not repeated in full below.

## Prerequisites

- **PHP 8.5 or newer**, on **both** the CLI binary (`php artisan …`) and the account's web vhost
  handler — they are not automatically the same version on a cPanel account, and a mismatch is
  the single most common cause of "the deploy pipeline reported success but the site 500s."
  The shared deployment action verifies the live handler; `htaccess-append.txt` supplies the
  equivalent configuration for manual release-bundle installs. Required extensions on both:
  `pdo_mysql`, `mbstring`, `gd`, `zip`,
  `intl`, `bcmath`, `openssl`, `exif`.
- **MySQL 8 or MariaDB 10.6+**, a dedicated database and user for this instance —
  `docs/adr/0002-supported-databases.md` is the supported-engine list; do not run against an
  engine outside it merely because the host offers it.
- `public/` as the document root; `app/`, `config/`, `storage/`, `.env`, and signing key
  material all live **outside** the web-served tree.

## Getting the release bundle

`scripts/build-release.sh [version]` produces `dist/bwh-esign-<version>.tar.gz` and a
`.sha256` sums file: a `git archive` of the committed tree (never the working tree — untracked
files and a stray `.env` cannot leak in), with `composer install --no-dev` and `pnpm run build`
run inside a scratch copy, assembled from the same application paths that
`.github/workflows/deploy.yml` gives the shared deployment action (`app`, `bootstrap`, `config`,
`database`, `public` — including the built `public/build/` assets, `resources`, `routes`,
`storage`, `vendor`, `artisan`, `composer.json`, `composer.lock`, `LICENSE`,
`THIRD_PARTY_NOTICES.md`) plus `htaccess-append.txt` and an `INSTALL.md` quick-start. The
`release-bundle` job in `.github/workflows/release-bundle.yml` runs this on every published
GitHub Release and attaches both files to it, so a production install does not need to run the
script itself — download the Release asset and verify its checksum instead:

```bash
sha256sum -c bwh-esign-<version>.tar.gz.sha256
```

## Install

1. **Unpack outside the webroot**, e.g. `~/bwh-esign/`, and point the account's document root
   at `~/bwh-esign/public`. Never replace a shared account's main `public_html` directory to
   install a subdomain application.
2. **Configure.** `cp .env.example .env` (not shipped in the bundle — copy it from the
   repository or from a previous install's template) and `php artisan key:generate`. Fill in
   database credentials, mail transport (never `log`/`array` in production —
   `docs/delivery/mail.md`), storage (`local`, which keeps documents under
   `storage/app/documents`, or an S3-compatible disk per `docs/BLOB_STORAGE.md`), and, if the
   web vhost's PHP version might differ from the CLI's, `ESIGN_CPANEL_WEB_PHP_VERSION` (used by
   `esign:doctor` below — see its own doc comment for exactly what it can and cannot verify).
3. **Diagnose before touching the database:**

   ```bash
   php artisan esign:doctor
   ```

   Checks PHP CLI version and extensions, the CLI-vs-configured-web PHP version, that
   `storage/` and `bootstrap/cache` are writable, that `.env` is present and `APP_KEY` is set,
   database connectivity and pending migrations, that the queue connection is `database`,
   `memory_limit`/`max_execution_time` against the minimums below, the scheduler heartbeat
   (see "What `esign:doctor` cannot detect" below), seal material readability and expiry, and
   that mail is not `log`/`array` in production. Exits non-zero on any failure and never prints
   a secret. Fix everything it reports before continuing — a deployment is not "working" merely
   because its home page loads (`docs/HANDOFF.md` section 13).
4. **Migrate a manual release-bundle install explicitly.** The GitHub deployment workflow runs
   this command through its pinned shared action; a manual install does not:

   ```bash
   php artisan migrate --force
   php artisan bherila-auth:provider-identity-cutover check
   ```

   The second command passes while no provider identity cutover is recorded. Once one is, it
   fails when the configuration disagrees with it (enforcement setting off, or the identity
   provider client incomplete); fix `.env` before bringing the site up. The GitHub deployment
   runs it from `scripts/deploy/verify-candidate.sh` before selecting a release
   ([provider-identity.md](provider-identity.md)).
5. **Optional: OAuth for agents.** To let people connect a chat client to one of their
   workspaces ([agent-oauth.md](agent-oauth.md)), generate the token signing pair once, into the
   shared `storage/`, and turn the server on:

   ```bash
   php artisan passport:keys
   # the key pair turns the agent OAuth server on; there is no other switch
   ```

   Upgrading to the release that adds agent connection generations (#279), or rolling back past
   it, has its own order and checks: [oauth-activation.md](oauth-activation.md).
6. **Bootstrap the first owner.** There is no default administrator and the first person to
   sign in is never promoted automatically — see
   [`docs/operations/bootstrap.md`](bootstrap.md) for the full SSO/standalone walkthrough:

   ```bash
   php artisan esign:bootstrap-owner --help
   ```
7. **Cron** — see below.
8. **Smoke test** — see below.

### What `esign:doctor` cannot detect

Two of its checks are proxies, not direct observations, and it says so in its own output:

- **The web PHP runtime.** A CLI script cannot ask the web SAPI what version it is running;
  they can be, and on cPanel sometimes are, two different `ea-phpNN` installations entirely.
  The check compares this CLI's version against the operator-supplied
  `ESIGN_CPANEL_WEB_PHP_VERSION`, not against a live read of the vhost. Keep that value in sync
  with the `AddHandler application/x-httpd-ea-phpNN` line `htaccess-append.txt` maintains in
  `public/.htaccess` on every deploy.
- **Cron presence.** There is no reliable, portable way for a PHP process to read another
  account's crontab. Instead it reuses the same scheduler-heartbeat probe `/health/ready` uses
  (`App\Domain\Delivery\Health\Probes\SchedulerHeartbeatProbe`,
  [`docs/operations/health.md`](health.md)): a cache key a scheduled task refreshes every
  minute. A `fail` here almost always means cron is not actually invoking `schedule:run`, but
  it is inference from an effect, not a direct read of the crontab — and a **brand new**
  install legitimately fails this check until cron has ticked at least once after step 6 below.

## Cron

Exactly two lines, both every minute, each with its own memory limit (no ini file next to the
application reaches the CLI) and a `# JOB:` id:

```cron
* * * * * cd "$HOME/bwh-esign" && /path/to/php -d memory_limit=1G artisan schedule:run > /dev/null 2>&1 # JOB:bwh-esign-scheduler
* * * * * cd "$HOME/bwh-esign" && /path/to/php -d memory_limit=1G artisan esign:queue:work-bounded > /dev/null 2>&1 # JOB:bwh-esign-queue-worker
```

**On a cPanel account, install them yourself** (see the crontab warning below). This
repository's own GitHub deployment does not target cPanel: `.github/workflows/deploy.yml` deploys
to a plain Linux host whose crontab carries equivalent lines behind a gate marker that each
deploy pauses and restores ([.github/workflows/README.md](../../.github/workflows/README.md)).

That deploy then runs `esign:doctor` on the host, and confirms through `/health/ready` that web
requests read documents in a child process (`document_isolation` is `ok`). Both run from
`scripts/deploy/verify-live.sh`, the action's verification hook, after the release is serving and
cron is restored; either failing fails the deploy.

### Atomic releases (GitHub deployment)

The workflow uses the shared action's atomic mode (`stable-directory` layout). Each deploy builds a
versioned candidate under `~/.deployments/<deploy-dir>/releases/`, runs migrations against it, and only
then swaps it into `~/<deploy-dir>`; the web server's document root is that directory's `public/`.
The previous three releases are kept.

What persists across releases:

- `storage/`, shared by every release (`persistent-paths: storage`): uploaded documents
  (`storage/app/documents`), the OAuth token signing pair if `passport:keys` made one
  (`storage/oauth-*.key`), logs and framework caches.
- `.env`, installed into each candidate from a server-owned file (it is never uploaded).
- Outside the application directory and so untouched: the seal certificate and key
  (`~/.config/esign/keys`), the delegated-access public key and `.env` backups (`~/.config/e-sign`),
  and the account crontab.

Nothing else in the application directory persists. Anything an operator leaves there by hand (for
example `.env.bak-*` copies) stays with the old release and is deleted when that release ages out;
keep such files under `~/.config/e-sign` instead.

`scripts/deploy/quiesce.sh` waits for running Artisan processes (the bounded worker, ad-hoc commands)
before `storage` is moved. If a deploy fails after migrations began, the selected release stays in
maintenance (`failure-policy: maintenance`); finish or recover it deliberately, then set the
`ATOMIC_RECOVERY_RELEASE_ID` variable to the owner the failed run reported.

**Edit crontabs via a file, never a pipeline through `crontab`.** `crontab -l | ... | crontab -`
silently replaces the *entire* crontab — every other job already on the account, not just this
one — the moment anything in that pipeline fails or emits something unexpected (a warning line,
a locale-dependent header, a truncated read). Write the desired lines to a file, review it, and
install it with `crontab <file>` (or edit in place with `crontab -e`), never a `-l | -` round
trip.

### Why two lines and not one, and what each does

- **`schedule:run`** drives Laravel's scheduler: expiry (`signing:expire`, hourly), reminders
  (`signing:remind`, daily), the API idempotency-key prune (hourly), the finalization resume
  sweep (`finalization:resume`, every five minutes — it matters most on this profile, where a
  cron tick that never fires is the ordinary way a queued finalization is lost), the delivery
  relay (`delivery:relay`, every minute — it re-dispatches webhook and mail work whose queued
  job was lost, for the same reason), and the scheduler heartbeat itself (every minute — the
  fact `esign:doctor` and `/health/ready` both read).
- **`esign:queue:work-bounded`** is this profile's substitute for a persistent queue daemon
  (`docs/HANDOFF.md` section 13; `App\Domain\Delivery\Queue\Console\WorkBoundedCommand`). Cron
  fires it once a minute; it takes a database-backed lease (the `worker_leases` table) before
  doing anything, so a tick that fires while the previous one is still running refuses to start
  a second worker rather than racing it. Once it holds the lease it runs
  `queue:work --stop-when-empty --max-time=<n> --max-jobs=<n> --memory=<mb>` on the `default`,
  mail, and webhook queues, heartbeating the lease between jobs, and releases it on exit.
  `--memory` (`ESIGN_QUEUE_MEMORY`, default 128) stops the worker after its current job once
  the process has used more than that many megabytes; the command then exits `12`, and the
  next tick starts a fresh process.

### Queue-delay characteristics

Because there is no persistent worker, a job's delay has two components: however long it sits
in `jobs` until the next cron tick picks it up (**up to ~60 s**, cron's own cadence — the
`queue` readiness probe's warn/fail thresholds, `esign.health.queue_warn_seconds` /
`queue_fail_seconds`, are calibrated against that, not against a daemon's near-zero pickup
latency), plus however long it takes the bounded worker to reach it once running (immediate,
unless the previous tick's worker is still draining a backlog). A burst well beyond what one
`--max-jobs`/`--max-time` window can drain in a minute empties over several cron ticks, not
instantly — expected and not a fault, as long as `/health/ready`'s `queue` probe is not
reporting `fail`.

### `--max-time` is not a hard per-job interrupt

`queue:work` only checks its time/job-count budget **between** jobs. A single job already
running when the budget expires finishes uninterrupted before the process exits — this command
cannot forcibly kill a running job, and does not try to; a host that lacks pcntl/process-
spawning capabilities cannot be assumed to offer that kind of control at all. This is exactly
why `esign.queue.lease_ttl` (default 15 minutes) must be configured comfortably larger than
`esign.queue.max_time` (default 50 s) plus the longest job's own timeout: a lease that expired
right at `max_time` would let the *next* cron tick decide a still-legitimately-running worker
was abandoned and start a second one over the same queue rows. The practical consequence for
document processing: **an oversized PDF must fail preflight before an invitation is ever sent**,
not depend on this mechanism to interrupt a hung sealing job after the fact (`docs/HANDOFF.md`
section 13; upload/preflight ceilings are `config/esign.php` → `documents`).

What does interrupt a running job is its own timeout, and only where pcntl is loaded. This command
passes no `--timeout`, so a job that names none gets `queue:work`'s default of **60 seconds**.
`FinalizeEnvelope` names its own, **600 seconds** (the Docker worker's `--timeout`): finalizing a
document set at the admitted ceilings was measured taking most of a minute on this profile before
it did ([capacity.md](capacity.md)), and a finalization killed at its timeout stays `finalizing`
until the resume sweep sends it back into the same timeout (after
`ESIGN_FINALIZATION_MAX_ABANDONED_ATTEMPTS`, default 3, such attempts in a row, the sweep fails it
visibly instead). The default `lease_ttl` (900 s)
outlasts `max_time` (50 s) plus that 600; keep it that way if you change either.

## Memory and time limits

`esign:doctor`'s `resource_limits` check compares `memory_limit` and `max_execution_time`
against `config('esign.cpanel.min_memory_bytes')` / `min_execution_seconds`, defaulting to
**512 MiB / 300 s**. Nothing in `docs/evidence/finalization.md` or the sealer's own
configuration states a measured floor for these — this is this diagnostic's own conservative
proposal for sealing a large synthetic PDF, not a number derived from a production corpus, and
`ESIGN_CPANEL_MIN_MEMORY_BYTES` / `ESIGN_CPANEL_MIN_EXECUTION_SECONDS` exist so a deployment
with real measurements can replace it. `-1` (memory) and `0` (execution time) both mean
"unlimited" to PHP and are treated as satisfying any minimum. The queue worker restarts
`max_execution_time` at the start of every job, so it bounds each job rather than the whole
worker run (PHP otherwise counts it once per process, in CPU seconds on Linux).

What finalization actually needs on this profile was measured at the admitted ceilings
([capacity.md](capacity.md)). With the cron line's **1G**, every document set the set ceilings
admit up to 100 MiB and 20 documents finalized, in 10–22 seconds on a 4-CPU development machine;
image-heavy sets at 100 MiB peaked at 839–841 MiB of PHP memory, above the 800 MiB operating
headroom, so **`-d memory_limit=1280M` on the queue-worker line** is the measured recommendation.
On a host that cannot start a document-read child (`document_isolation` falls back to in-process)
the peak is about 90 MiB higher. The account's own memory limit (CloudLinux LVE, for example)
counts the whole process tree, child included: about 950 MiB at the ceilings. Sets are held to
`ESIGN_DOCUMENTS_MAX_SET_PAGES` (default 1,500) pages at admission. A 1G worker finalized up to
about 3,000, so you can raise it that far on this profile and no further; see the capacity
document.

For the **CLI** SAPI the cron lines run under, the limit is on each cron line itself
(`-d memory_limit=1G`, above), because no ini file next to the application is read by the CLI.
The web SAPI's own limits govern request-time work (uploads, the editor) and are configured
separately. Under a **LiteSpeed** web SAPI, `.user.ini` is silently ignored. Instead,
`public/.htaccess` sets `memory_limit` with `php_value` inside `<IfModule LiteSpeed>`, which
LiteSpeed does honour.

The deploy verifies the web value rather than trusting a file:
The pinned shared deployment action writes a one-line PHP file with an unguessable name into
`public/`, fetches it through the site's URL, and always deletes it. The deploy fails when the
vhost runs another PHP version or a `memory_limit` below 1024M. See also the CLI-vs-web split
that `esign:doctor`'s `web_php_version` check exists to catch.

The evidence export download runs under the **web** SAPI. It streams every member through private
staging files rather than holding them, so its PHP memory stays around 1–2 MiB over the request's
baseline whatever the document set weighs; what it does need is temporary disk, about twice the
export's member total (600–800 MiB for a set at the ceilings), in the account's temporary directory.
Numbers and their sources: `docs/operations/deploy-docker.md` → "Evidence export: memory and
temporary space".

## Process isolation for document reads

Every read of an uploaded PDF — preflight at upload, text extraction for the Firma facade, assembly at
finalization — runs in a child PHP process with a hard `memory_limit` and a wall-clock deadline when
the host can start one ([`docs/adr/0006-process-bounded-document-reads.md`](../adr/0006-process-bounded-document-reads.md)).
`ESIGN_DOCUMENTS_ISOLATION=auto`, the default, uses a child wherever one can be started and trusted,
and falls back to in-process otherwise. The `document_isolation` check says which one a read will
actually get, and why — **in the SAPI it runs in**: `esign:doctor` answers for the cron lines (the queue
reads documents at finalization), and `/health/ready` answers for web requests (uploads are read there).
The two can differ on this profile, so check both.

**Set `ESIGN_DOCUMENTS_ISOLATION_PHP_BINARY` on this profile**, to the same full CLI path the cron lines
use (for example `/opt/cpanel/ea-php85/root/usr/bin/php`). Two things make the default search unreliable
here:

- Under the web handler, PHP's own idea of its binary is the LiteSpeed/FPM handler, not a CLI, so a web
  request cannot start a child from it.
- The first `php` on the account's path is routinely an **older** installation than the one serving the
  site. A child started from it would fail Composer's platform check on every read. The trial child
  catches this — it only trusts a binary that runs this application's PHP major and minor version,
  honours `-d memory_limit`, and has every extension the PDF library requires — and under `auto` the read
  then falls back to in-process, which works but loses the hard bound. The check reports it as a warning
  saying which of those failed.

A child starts in tens of milliseconds, because it loads Composer's autoloader and the PDF adapters and
nothing else. Under `ESIGN_DOCUMENTS_ISOLATION=process`, a host that cannot start a trusted child
refuses to read documents instead of reading them without the bound, and the check fails. **Once both
`esign:doctor` and `/health/ready` report `document_isolation` as `ok`, set
`ESIGN_DOCUMENTS_ISOLATION=process`**, so a later change that removes the child refuses reads visibly
instead of quietly dropping the hard bound.

The web handler's and the CLI's own `memory_limit` still matter for everything that is not a document
read, and on a LiteSpeed web SAPI `.user.ini` may be silently ignored: verify the running values through
the vhost, not from the file (see "Memory and time limits" above).

## Key isolation on shared hosting

The PHP-FPM/LSAPI web process and the cron-driven queue worker run as **the same OS user** on
this profile — there is no second, separately-privileged process to mount the signing key into
the way Docker's `esign-worker` role gets it and nothing else does. Restrictive file permissions
(`0440`, owned by the account) keep the key unreadable to *other* accounts on the box, but not to
a code-execution bug in this account's own web-facing PHP. This is a property of the shared-
hosting model, not something a configuration change on this repository's side can close. Full
detail: `docs/operations/deploy-docker.md` → "What the shared-hosting (cPanel) profile cannot
provide", and the key rotation/compromise runbook: `docs/operations/seal-key-management.md`.

## Backups

Four things, four distinct handling policies — never one "back everything up together" job:

1. **Database.** Standard MySQL/MariaDB dump/backup tooling for the account's engine.
2. **Artifact storage.** The `documents` disk (local directory or S3-compatible bucket per
   `docs/BLOB_STORAGE.md`). Garage and R2 have no Object Lock, so this is a durability backup,
   not WORM or legal hold — application-level deletion restrictions are the legal-hold
   mechanism, not the storage layer.
3. **Encryption secrets.** `APP_KEY` — decrypts every encrypted column. Losing it makes that
   data unrecoverable; regenerating it against a populated database does the same thing.
4. **Signing material.** The seal certificate/private key, handled per
   `docs/operations/seal-key-management.md` — versioned, rotated on its own schedule, and never
   backed up alongside `APP_KEY` or application data.

Test restores into an isolated environment with outbound mail/webhooks suppressed, and verify
restored documents against their recorded SHA-256 digests and signatures — a restore that
"looks" complete but silently corrupted a document's bytes is worse than an obvious failure.
The commands, the drill configuration and the checks are in [`backups.md`](backups.md). On a local
documents disk, the documents backup is a copy of `storage/app/documents` (for example
`rsync -a`), restored into the drill install's own `storage/app/documents`. CI's `cpanel-e2e` job
runs exactly that procedure against this profile on every change (see "End-to-end smoke test"
below).

## End-to-end smoke test

`docs/HANDOFF.md` section 13: a deployment is not "working" merely because its home page loads.
Run this after every install and after every worker-affecting change:

1. **Authenticate** as the bootstrapped owner (SSO or standalone, per `docs/operations/
   bootstrap.md`).
2. **Upload** a synthetic PDF and confirm preflight accepts it.
3. **Invite** a recipient and confirm the invitation mail is sent (not just queued — check
   `esign:mail:backlog` or `/health/ready`'s `mail_backlog` probe).
4. **Sign** as the guest recipient: open the mail-preview link (GET must be harmless — it must
   not consume the token), start the signing session, and submit.
5. **Seal**: confirm the envelope reaches `completed` once the bounded worker's next cron tick
   picks up the finalization job — allow up to the queue-delay window above.
6. **Download** the executed PDF and the evidence bundle.
7. **Validate** the sealed artifact independently (`scripts/validate-seal.sh` against a copy of
   the executed PDF, or an external tool) — a passing in-process check alone is not sufficient
   proof (`docs/HANDOFF.md`'s crypto/trust release gate).
8. **Deliver a verified webhook**: register a receiver (`esign:webhook:endpoint:create`), confirm
   the completion event arrives with a valid signature, and confirm the receiver's 2xx clears the
   delivery (`docs/delivery/webhooks.md`).
9. **Recover after a worker interruption**: kill the bounded worker mid-job (or simulate by
   letting a cron tick's `--max-time` lapse) and confirm the next tick's lease takeover resumes
   work rather than duplicating it or losing the envelope — `docs/evidence/finalization.md`'s
   Recovery table describes exactly what a crash at each point leaves behind and what the retry
   does.

### What CI runs of this checklist

The `cpanel-e2e` job (`scripts/e2e/cpanel-smoke.sh`, issue
[#37](https://github.com/bherila/e-sign/issues/37)) runs this profile from the release bundle on
every backend or frontend change: the install steps above with PHP-FPM behind a TLS front, the
two cron lines, `esign:doctor` and `/health/ready`, and then the scenario the Docker profile's
`compose-e2e` job also runs (`scripts/e2e/scenario.sh`). In checklist terms:

- **Automated:** an API credential in place of step 1's interactive sign-in; steps 2 to 6 through
  the Firma-compatible facade and the guest pages, with the invitation required to reach
  `sent_to_provider`; step 9, with the bounded worker killed with SIGKILL inside the finalization
  job. Nothing is run by hand afterwards: ticks refuse to start a second worker while the dead
  one's lease is live, a later tick takes the expired lease over and retires the killed attempt,
  and the scheduled `finalization:resume` sweep re-queues the envelope. Exactly one executed PDF
  must result, downloading with its recorded digest, and `esign:artifacts:verify` must pass.
- **Not in that job:** step 6's evidence bundle, step 7's *independent* validation (the
  `validation` and `pades-profile` jobs run pyHanko and DSS on one candidate artifact set
  sealed by the `seal-candidates` job, digest-verified, and DSS also on the committed specimens), and
  step 8's webhook delivery (covered in-process by `tests/EndToEnd/WebhookReliabilityTest`).
- **Stand-ins:** nginx for the account's Apache or LiteSpeed vhost, a shell loop for the cron
  daemon, and the worker line ticked every 15 seconds rather than every minute to keep the job
  short; the scheduler line still runs once a minute. Overlapping ticks are what the lease
  exists for, so the faster tick exercises it more, not less.

The same job then runs the backup and restore drill in [`backups.md`](backups.md) against the
completed agreement.

## See also

- [`docs/operations/deploy-docker.md`](deploy-docker.md) — the Docker profile, for comparison.
- [`docs/operations/health.md`](health.md) — `/up`, `/health/ready`, and every probe
  `esign:doctor` reuses.
- [`docs/operations/seal-key-management.md`](seal-key-management.md) — signing key rotation and
  compromise response.
- [`docs/operations/bootstrap.md`](bootstrap.md) — first-owner provisioning.
- [`docs/delivery/webhooks.md`](../delivery/webhooks.md), [`docs/delivery/mail.md`](../delivery/mail.md).

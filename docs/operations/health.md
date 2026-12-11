# Runbook: health and readiness

BWH eSign exposes two HTTP probes. They answer different questions and have different
audiences; do not point a load balancer at the detailed one or an operator dashboard at the
minimal one.

| Route | Purpose | Checks | Audience |
|---|---|---|---|
| `GET /up` | Liveness | Only that the PHP process answers HTTP. No database, no dependencies. Laravel's built-in probe (`bootstrap/app.php`, `health: '/up'`). | Load balancers, container orchestrators |
| `GET /health/ready` | Readiness | Database, queue lag, scheduler heartbeat, storage, mail configuration, mail backlog, webhook backlog, signing material, TSA configuration, artifact integrity. | Operators, uptime monitors |

## `/health/ready`

Every response, from every caller, has an HTTP status:

- **200** — overall status `ok` or `degraded` (some probe warned).
- **503** — overall status `fail` (some probe failed).

The **body** depends on who is asking:

- An **unauthenticated or unrecognized caller** gets exactly `{"status": "ok"}`,
  `{"status": "degraded"}`, or `{"status": "fail"}` — enough for a load balancer or uptime
  monitor to act on, nothing else.
- An **authorized caller** gets the full body: overall status plus a `status` and short
  `message` per probe. The message is always a plain human sentence — never a secret, a
  hostname, a filesystem path, a DSN, or a document name. `tests/Feature/Delivery/HealthReadyEndpointTest.php`
  asserts the detailed body contains none of `APP_KEY`, a database password, a configured
  path, or a mail host, and every probe's own tests cover its specific "never leak this"
  cases (e.g. `SigningMaterialProbeTest` never returns the private key's contents or path).

### Authorizing as an operator

A caller is authorized if either is true:

1. It presents `Authorization: Bearer <ESIGN_HEALTH_TOKEN>`, compared with `hash_equals()`
   (timing-safe) against `config('esign.health_token')`. Leave `ESIGN_HEALTH_TOKEN` unset to
   disable the token path entirely.
2. It connects from a source IP inside `ESIGN_HEALTH_ALLOW_CIDRS` (comma-separated CIDRs,
   IPv4 or IPv6). The default, `127.0.0.1/32,::1/128`, allows only loopback — i.e. a sidecar
   or a monitoring agent running on the same host. Widen it deliberately; it is not
   authentication, only a source-address filter.

Both are configured in `.env`:

```dotenv
ESIGN_HEALTH_TOKEN=
ESIGN_HEALTH_ALLOW_CIDRS=127.0.0.1/32,::1/128
```

### Probes

| Probe key | `ok` | `warn` | `fail` |
|---|---|---|---|
| `database` | Connects; no pending migrations | Pending migrations exist | Connection failed |
| `queue` | Oldest pending job's `available_at` is recent; no jobs failed in the last 24h | Oldest job age exceeds `esign.health.queue_warn_seconds` (default 120s), or ≥1 job failed in the last 24h | Oldest job age exceeds `esign.health.queue_fail_seconds` (default 600s) |
| `scheduler` | Heartbeat cache key refreshed within `esign.health.scheduler_warn_seconds` (default 180s) | Heartbeat older than that, within `esign.health.scheduler_fail_seconds` (default 600s) | Heartbeat older than that, or never recorded |
| `storage` | Write, read-back, and delete of a small probe file on the default disk succeed | — | Any step fails |
| `mail` | `mail.default` is a delivering transport, or the app is not in production | — | `mail.default` is `log` or `array` while `APP_ENV=production` |
| `mail_backlog` | No message is stuck in `queued`, and no envelope event's mail is unwritten, beyond `esign.mail.backlog_warn_seconds` (default 300s), and fewer than `esign.mail.failed_warn_count` (default 1) reached `failed` in the last 24h | Oldest `queued` message, or oldest envelope event whose mail is not yet written, is older than the warn threshold, or the 24h `failed` count has reached `failed_warn_count` | Either age exceeds `esign.mail.backlog_fail_seconds` (default 1800s), the 24h `failed` count has reached `esign.mail.failed_fail_count` (default 25), or the outbox tables are unreadable |
| `webhook_backlog` | No overdue work, and no disabled endpoint | The oldest overdue work — a delivery past its due time, an event not yet fanned out, or a retry that was never written — exceeds `esign.delivery.webhooks.backlog_warn_seconds` (default 300s), or ≥1 endpoint is disabled | That age exceeds `esign.delivery.webhooks.backlog_fail_seconds` (default 1800s), or the outbox tables are unavailable |
| `signing_material` | Certificate and private key paths are configured and readable, the certificate expires more than `esign.health.cert_warn_days` (default 30) days out, and every seal key id named by a published artifact resolves to a certificate here | Unset outside production, or the certificate expires within the warn window | Unset in production, unreadable, unparseable, expired, or **some published artifact names a seal key id this deployment can no longer resolve**. With `ESIGN_SEAL_READINESS=attested` and no readable key in this process (the Docker web role), the worker's attestation is reported instead: `fail` when it is missing, older than `esign.seal.readiness_max_age_minutes`, records the material unusable, or names an expired certificate; `warn` inside the expiry window; the rotation half is then the worker's to check |
| `oauth_signing_keys` | Agent OAuth is off (no signing keys configured), or the key pair Passport loads (the `PASSPORT_*_KEY` variables, which may hold the key or a path to it, else `storage/oauth-*.key`) loads as Passport loads it, is RSA of at least 2048 bits, and signs a probe value that its public half verifies | — | Agent OAuth is on but a key is missing, unreadable, not a key, or a file with permissions wider than 600/660 (Passport refuses those); is not RSA; is below 2048 bits (the token signer refuses it); or the two halves do not belong together. Any of these fails every token exchange and every OAuth request. Never prints key material or paths, only where each key came from. Also in `esign:doctor`. On Docker only the web role holds the pair, so read it there; any other role reports OAuth as off |
| `tsa` | `ESIGN_TSA_URL` unset, or set and parses as `http`/`https` | — | Set but not a valid `http(s)` URL |
| `artifact_integrity` | The last completed `esign:artifacts:verify` run passed and finished within `esign.retention.verification_warn_days` (default 8) | That run passed but is older than the window, or no verification has ever completed | The last completed run found a digest mismatch, a missing object, or a seal that no longer validates |
| `finalization_backlog` | No envelope has been waiting to finalize longer than `esign.finalization.resume_after_minutes` (default 10) | At least one has | More than 10 have, one of them has waited an hour, or the tables are unreadable |
| `document_isolation` | Document reads **in web requests** run in a trusted child process with hard memory and time limits ([ADR 0006](../adr/0006-process-bounded-document-reads.md)) | Reads run in-process: `ESIGN_DOCUMENTS_ISOLATION=in_process`, or `auto` found no child it can trust (the message says why) | `ESIGN_DOCUMENTS_ISOLATION=process` and no trusted child, so documents cannot be read. `esign:doctor` runs the same probe for command-line reads; each run here starts one trial child |

The queue, scheduler, and certificate thresholds live in `config/esign.php` under the
`health` key and are each overridable by an `ESIGN_HEALTH_*` environment variable. The mail
backlog thresholds live under the `mail` key, overridable by `ESIGN_MAIL_BACKLOG_*` and
`ESIGN_MAIL_FAILED_*`. The artifact-integrity window lives under `retention`, overridable by
`ESIGN_RETENTION_VERIFICATION_WARN_DAYS`. The finalization window lives under `finalization`,
overridable by `ESIGN_FINALIZATION_RESUME_AFTER_MINUTES`; the count and the age at which that
probe fails are fixed in the probe. An envelope whose last `ESIGN_FINALIZATION_MAX_ABANDONED_ATTEMPTS`
(default 3) attempts all ended without a result leaves the backlog: the sweep moves it to
`finalization_failed` rather than re-dispatching it again.

**Overall status** is the worst of every probe: `ok` only if all probes are `ok`, `degraded`
if the worst is a `warn`, `fail` if any probe `fail`s.

### Notable design choices

- **`signing_material` never reads the private key past `is_readable()`.** It only opens and
  parses the certificate (via `openssl_x509_parse`) to report expiry.
- **`signing_material` also asks whether the past is still verifiable.** Every artifact records
  the seal key id that produced it. If any published artifact names an id that no longer
  resolves to a certificate — the usual cause is a rotation that dropped the outgoing key out
  of `ESIGN_SEAL_RETIRED_KEYS` — the probe fails. It is an evidence gap, not a nuisance: the
  bytes are intact and nobody on this host can say who sealed them. The check is a `DISTINCT`
  over an indexed column, so it costs the number of key versions rather than the number of
  artifacts, and it runs only once the active material is readable here — so the Docker web role,
  which mounts no seal material by design, reports the worker's attestation (or, without
  `ESIGN_SEAL_READINESS=attested`, the missing material) and stops rather than reporting every
  artifact as unattributable. See
  [`docs/operations/seal-key-management.md`](seal-key-management.md).
- **`tsa` never makes a network call.** It only checks that the configured URL is
  well-formed. Actual TSA reachability is checked by the worker at signing time, where an
  unreachable TSA is a signing error, not a silent downgrade to a B-B signature — see
  `docs/HANDOFF.md` §9.
- **`mail_backlog` is not the same check as `mail`.** `mail` asks whether a delivering
  transport is configured; `mail_backlog` asks whether messages are actually leaving. The
  failure it exists to catch is the one where configuration is perfect and nothing is being
  sent because no queue worker is running on the `mail` queue. It counts `queued` only: a
  message at `sent_to_provider` is out of the application's hands, and counting it would make
  a working deployment look broken whenever a provider was slow with feedback. `sent_to_provider`
  is not delivery — see `docs/delivery/mail.md`. It also counts the step before a message
  exists: an envelope event that owes mail writes an `envelope_mail_intents` row in its
  transaction, and one still unscheduled is mail that should exist and does not. A lost
  scheduling job leaves no `outbound_mails` row to be old, so without this a lost completion
  notice would read as an empty, healthy outbox. Both ages are cleared by
  `esign:delivery:relay` (every minute) once they are a relay lease old, so a backlog that
  outlives the warn threshold means the relay or the mail worker is not running.
- **`webhook_backlog` measures overdue work, not scheduled work.** A retry deliberately
  waiting twelve hours for a broken receiver is the retry schedule doing its job; counting it
  as backlog would make a healthy instance with one bad endpoint look like a stalled queue.
  Only deliveries whose `next_attempt_at` has passed count towards the age — and two kinds of
  work that have no pending delivery at all: an event not yet fanned out
  (`outbox_events.fanned_out_at` null, aged from when it was recorded), and a failed attempt
  whose promised retry was never written (aged from when it fell due). Starting from delivery
  rows alone, an event whose fan-out job was lost would never appear. These are the sets
  `esign:delivery:relay` recovers every minute, read by the same queries, so a backlog that
  survives past the warn threshold means the relay is not running (check the `scheduler`
  probe) or is failing. A disabled
  endpoint warns rather than fails: delivery to it has stopped and an operator needs to know,
  but the instance is not unready. The message names no endpoint and no URL;
  `php artisan esign:webhook:backlog` prints the same snapshot with more detail, and
  `docs/delivery/webhooks.md` is the runbook.
- **`artifact_integrity` verifies nothing itself.** Re-hashing every published artifact is
  minutes of I/O, so an endpoint that did it would either time out or become a way to make
  the instance unavailable by requesting it repeatedly. `esign:artifacts:verify` does the
  work on the weekly schedule in `routes/console.php` and records the outcome in
  `artifact_verification_runs`; the probe reads the last completed row. That split creates a
  second failure mode and the probe treats it as the more important one: a verification that
  **stopped running** is worse than one that ran and failed, because a failure is visible and
  a silence is not — so an old result warns even when it passed. A verification that has
  never run warns rather than fails, because a freshly provisioned instance has no artifacts
  and no schedule history, and failing readiness there would make a correct deployment look
  broken on its first day. Artifacts whose blob purge has been decided
  (`envelopes.purge_decided_at`) are skipped: bytes removed on purpose are not an integrity
  failure. A soft-deleted envelope's are *not* skipped until then, because soft deletion is
  reversible and its bytes are still promised (`docs/operations/retention.md`).
- **`finalization_backlog` is not the `queue` probe.** `queue` measures work that is on the
  queue and late. The failure this one exists to catch is the work that is not on the queue at
  all: an envelope everybody signed, whose `FinalizeEnvelope` job was lost with a worker, a
  restore, or a purge. The queue is then empty and green while a signer waits for an agreement
  nothing will ever seal. It counts exactly the set `esign:finalization:resume` re-dispatches
  every five minutes — both read the same reader, so an operator can never see a backlog the
  sweep would not clear. Any waiting envelope warns rather than being ignored, because one
  sweep should have cleared it: a backlog still there at the next scrape means the sweep is not
  running or the work is not being picked up. Envelopes in `finalization_failed` are not
  counted; that is a visible state with its own event, retried deliberately
  (`docs/evidence/finalization.md`). The message carries a count and an age, never an envelope
  id, a title, or a workspace.
- **The scheduler heartbeat** is written by a task in `routes/console.php`
  (`Schedule::call(...)->everyMinute()`) that stores the current time under the cache key
  `App\Domain\Delivery\Health\SchedulerHeartbeat::CACHE_KEY`. If `scheduler` reports `fail`,
  the most common cause is that cron is not actually invoking `php artisan schedule:run` every
  minute on this deployment — check the cPanel/Docker scheduler wiring described in
  `docs/HANDOFF.md` §13 before assuming an application bug.

### Where the code lives

- Probe contracts and implementations: `app/Domain/Delivery/Health/` (interface `HealthProbe`,
  value objects `ProbeResult`/`HealthStatus`/`ReadinessReport`, orchestrator
  `ReadinessChecker`, and `Probes/*` for each check). `ArtifactIntegrityProbe` lives there with
  the others and reads `App\Domain\Evidence\Retention\ArtifactVerificationRun`, which the
  Evidence module writes.
- HTTP surface: `app/Http/Controllers/HealthController.php`, routed from
  `routes/health.php`, registered via the `then:` hook in `bootstrap/app.php` (not merged into
  `web.php`/`api.php`, so it never picks up session or CSRF middleware).
- Probe list wiring: `app/Providers/HealthServiceProvider.php`.
- Configuration: `config/esign.php`.

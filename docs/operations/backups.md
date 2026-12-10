# Runbook: backups and the restore drill

Four things need backing up, they need it in different ways, and the only thing that turns a
backup into a backup is having restored it.

Issue [#40](https://github.com/bherila/e-sign/issues/40). Retention and deletion are
[`retention.md`](retention.md); the deployment shapes are
[`deploy-docker.md`](deploy-docker.md) and `docs/HANDOFF.md` §13.

## The four things, and why they are not one thing

| What | Where it lives | Backed up | Restoring it without the others |
|---|---|---|---|
| **Database** | MySQL 8 / MariaDB in production, SQLite in development | Logical dump, on a schedule | Every agreement is a row pointing at bytes that are not there |
| **Documents disk** | The `documents` disk — uploads, review revisions, published artifacts | Object-store or filesystem copy | Every digest is orphaned; nothing can be located |
| **`.env`** | Not in git, never in an image | With the secret store, not with the dump | `APP_KEY` is gone, so encrypted columns and signed cookies are unreadable |
| **Seal key material** | `/etc/esign/keys`, mounted only into the worker | **Separately, under different handling** | Nothing new can be sealed; already-sealed documents still verify |

They are separate backups because they have different blast radii. A database dump is
routine operational data and belongs on the ordinary schedule. The seal private key is the
one artifact whose disclosure lets somebody forge this service's seal on any document, and
it must not be sitting in the same bucket as the nightly dump — an operator who can read
backups to answer a support question should not thereby be able to sign agreements.

### What to back up, concretely

```bash
# 1. Database. Consistent, transactional, and with routines/triggers if you added any.
#    Name the database without --databases: the dump then carries no CREATE DATABASE/USE, so it
#    loads into whatever database the restore names (the drill restores into esign_drill).
mysqldump --single-transaction --quick --routines --events \
  esign > esign-$(date -u +%Y%m%dT%H%M%SZ).sql

# 2. The manifest, taken next to the dump. See "The manifest" below.
php artisan esign:backup:manifest --path=/backup/esign-manifest.json

# 3. The documents disk.
#    Object store: server-side copy or replication to a bucket with separate credentials.
#    Local disk:   rsync of storage/app/documents (never --delete onto the live tree).

# 4. .env — into the secret store, alongside the other secrets for this deployment.
#    With the OAuth server on, its token signing pair goes there too: in .env, or
#    storage/oauth-*.key on shared hosting. Losing it only makes people reconnect their agents
#    (docs/operations/agent-oauth.md).

# 5. Seal key material — separately. See "Seal key material" below.
```

The manifest step goes **in the same script as the dump**, not in a later cron entry. A
manifest taken an hour after the dump describes a different database, and the comparison
then produces failures that mean nothing — which is how a check gets switched off.

The shared action used by `.github/workflows/deploy.yml` excludes `/storage/app/*` from its
`rsync --delete`, so
`storage/app/documents` and `storage/app/backups` survive a deploy. That exclusion is the
only thing standing between a green deploy and an empty documents disk on a local-disk
deployment (`docs/BLOB_STORAGE.md` rule 2). Do not remove it, and add a matching exclusion
in the same commit as any new local disk.

### Seal key material

Different handling, in every dimension:

- **Separate destination.** Not the backup bucket. A secret store, or offline media held
  where the deployment's operators are not the only people who can reach it.
- **Separate credentials.** Whatever can read the database dump must not be able to read
  this.
- **Encrypted at rest with a passphrase that is not in `.env`.** `.env` travels with the
  application backup; a passphrase in it makes the two backups one backup.
- **Versioned, not overwritten.** `ESIGN_SEAL_KEY_ID` is recorded on every artifact
  precisely so a document sealed before a rotation stays attributable. Restoring only the
  current key leaves older artifacts unverifiable against their recorded key id. Keep every
  retired certificate — the *certificate*, at minimum, forever; see
  [`seal-key-management.md`](seal-key-management.md).
- **Not in a restore drill.** The drill does not need to seal anything, and mounting the
  real key into a throwaway environment is how a private key ends up in a snapshot nobody
  is tracking. Leave the active `ESIGN_SEAL_*` settings empty there; `signing_material` in
  `/health/ready` will report `fail`, which is correct — that instance genuinely cannot
  seal. The drill does need the **certificates**: verification resolves each artifact's
  recorded key id to its certificate, and an artifact whose key id resolves to nothing is
  reported as unattributable and fails the drill. Register every key id the artifacts record
  through `ESIGN_SEAL_RETIRED_KEYS`, certificate and chain only (see "Build a throwaway
  environment" below).

**Losing the seal private key is survivable; disclosing it is not.** Already-published
artifacts carry the full certificate chain inside their CMS and keep verifying without it.
What is lost is the ability to seal new documents under the same key id, which is a
rotation. Weight the two accordingly when deciding where the backup goes.

### Off-host copies

`docs/HANDOFF.md` section 12 is explicit: *"Use independently administered off-host copies
for stronger deletion/tampering resilience; same-host duplication alone is not
independence."*

Garage's documented S3 implementation has neither Object Lock nor object versioning, so
nothing at the storage layer prevents an object being deleted or replaced. The legal hold in
this application is a column the code consults (see [`retention.md`](retention.md)); it is
not bucket-enforced and is not WORM. An independently administered copy — different
credentials, different administrator, different host — is the only thing in this design that
resists a deletion somebody with production access actually intends. Treat it as a
requirement rather than a nicety if the agreements matter.

## The manifest

`esign:backup:manifest` writes JSON next to the dump:

```json
{
  "schema_version": 1,
  "generated_at": "2026-09-08T02:31:07+00:00",
  "app_env": "production",
  "database_driver": "mysql",
  "volatile_tables": ["cache", "sessions", "jobs", "..."],
  "tables": { "envelopes": 1841, "artifacts": 5523, "recipient_attestations": 3702, "...": 0 },
  "artifacts": {
    "count": 5523,
    "bytes": 8241002331,
    "digest_total": "9f2c…"
  }
}
```

Why it exists: **a restore that silently drops rows looks exactly like a restore that
worked.** A dump taken while a transaction was open, a table caught by a stale
`--ignore-table`, an import that ran out of disk 90% of the way through — each produces a
database that connects, migrates, and serves pages. The only way to notice is to have
written down what was there.

- **Table counts** are derived from the live schema rather than a hardcoded list, so a table
  added next month is covered without anybody remembering to add it.
- **`digest_total`** is the SHA-256 of the sorted `kind:sha256` lines of every published
  artifact. One string that changes if any artifact is added, removed, or has a different
  digest. Comparing one value is what makes the check usable in a runbook.
- **Volatile tables** — sessions, cache, the queue tables, idempotency keys, verification runs
  and the cPanel bounded worker's lease — are counted and then excluded from the comparison. A
  restored copy legitimately has a different number of queued jobs, and the lease row comes
  and goes with every cron tick, so comparing them would fail drills for no reason.

The manifest contains counts and digests only: no document bytes, no addresses, no key
material. It is safe next to the dump.

## The restore drill

A backup you have not restored is a hypothesis. Run this on a schedule you can defend —
quarterly is a reasonable floor, and after any change to the storage backend, the database
engine, or the backup tooling.

### 1. Build a throwaway environment

A container, a VM, a scratch database. Nothing it can reach may be production.

```dotenv
APP_ENV=drill                  # anything but production; the drill refuses production
ESIGN_RESTORE_DRILL=1          # suppression + the drill commands' precondition
APP_URL=http://localhost:8080

MAIL_MAILER=log                # belt; ESIGN_RESTORE_DRILL is the braces
QUEUE_CONNECTION=sync

# Point at the restored copies, never the live ones. The documents disk reads the
# ESIGN_DOCUMENTS_AWS_* variables first, so a copied .env that sets them points at the live
# bucket until they are overridden here; AWS_BUCKET alone does not do it.
DB_DATABASE=esign_drill
ESIGN_DOCUMENTS_AWS_BUCKET=esign-drill
ESIGN_DOCUMENTS_AWS_ACCESS_KEY_ID=…       # read-only credentials for the restored copy
ESIGN_DOCUMENTS_AWS_SECRET_ACCESS_KEY=…
# A local documents disk (ESIGN_DOCUMENTS_DRIVER=local) is storage/app/documents of the
# drill's own install: restore the copy there.

# No private key. The certificates of every key id the artifacts record, so their seals can
# be re-validated: key id|certificate|chain, comma-separated for more than one.
ESIGN_SEAL_KEY_ID=
ESIGN_SEAL_CERTIFICATE_PATH=
ESIGN_SEAL_PRIVATE_KEY_PATH=
ESIGN_SEAL_CHAIN_PATH=
ESIGN_SEAL_RETIRED_KEYS="seal-2026-a|/drill/certs/seal.crt|/drill/certs/chain.crt"
```

**`ESIGN_RESTORE_DRILL=1` is not optional and not cosmetic.** The restored database holds
real recipient addresses, real webhook endpoint URLs, and queued mail and pending deliveries
against both. Nothing in the data says "you are a copy". With the variable set:

- `MailOutbox::enqueue()` and `resend()` refuse, so nothing new is queued.
- `OutboundMailSender::send()` refuses, so the rows the copy *inherited* are not sent either.
  This is the one that matters — those were queued before the backup was taken, so guarding
  only the enqueue end would suppress nothing.
- `WebhookDispatcher` refuses to create any attempt, and `DeliverWebhook` refuses before it
  puts anything on the wire.

Each is a refusal, not a redirect to a log mailer. A suppressed send recorded as a
successful one would make the copy's own mail rows lie, and the point of the drill is to find
out what the restored instance actually does.

Do **not** start a queue worker in the drill environment. The guard means an accidental one
fails loudly rather than sending, but the correct configuration is not to run one.

### 2. Restore

```bash
mysql -e 'CREATE DATABASE esign_drill'
mysql esign_drill < esign-20260908T023107Z.sql
# Copy the documents bucket/directory into the drill's own.
# Copy .env from the secret store and edit it as above. Do NOT mount the seal private key.
php artisan config:clear
```

Do not run `php artisan migrate` as part of the drill. The dump carries the schema it was
taken with, and migrating changes what you are verifying. If the current release needs a
migration the dump predates, that is a *second* exercise — restore, verify, then migrate,
and verify again.

### 3. Verify

```bash
php artisan esign:restore:verify --manifest=/backup/esign-manifest.json
```

It refuses unless `ESIGN_RESTORE_DRILL=1` **and** `APP_ENV != production`. Both, because a
variable can be set anywhere and every staging instance satisfies the second on its own.

Then it does three things, and all must pass:

1. **Manifest comparison.** Every non-volatile table's row count, plus the artifact count
   and digest total. Catches the truncated dump, the excluded table, the import that ran
   short.
2. **Retained-object inventory.** Every stored object the restored database still names is
   read back through the storage adapter and re-hashed against the digest its row recorded,
   class by class (below). Catches the likelier failure: a database that restored perfectly
   beside an object store that did not. The two are backed up by different mechanisms on
   different schedules, so they fail independently, and an object store can come back
   *partly* — the artifacts present, the uploads that preceded them not.
3. **Artifact integrity verification.** Every published artifact whose purge has not been
   decided — a soft-deleted or held envelope's included — re-read, re-hashed, and its seal
   re-validated against the certificate its row recorded.

Exit status is non-zero if any fails, so the drill can be a step in a script rather than
something somebody reads. The last error line names every class that did not come back
intact, for example `Object classes that did not restore intact: original_upload,
document_revision.`

#### The classes, and what each expects

The inventory is typed (`App\Domain\Evidence\Retention\Inventory\RetainedObjectClass`), and a
test walks the schema and fails if a storage-key-shaped column, or a reference to
`document_revisions`, is not mapped to a class. Soft-deleted rows are *not* exempt: a soft
delete is reversible, so its bytes must have come back too.

| Class | Rows that retain the object | Expected digest | Exempt (not read, counted) |
|---|---|---|---|
| `original_upload` | `documents.original_disk` / `original_path` | `documents.original_sha256` | — |
| `document_revision` | `document_revisions` (original and reviewed) | `document_revisions.sha256` | — |
| `template_document` | the revision each `template_versions` and `template_version_documents` row names | the revision's digest; the snapshotted `template_version_documents.sha256` | — |
| `envelope_document` | the revision each `envelopes` and `envelope_documents` row names, for every envelope, pending ones included | `envelopes.document_sha256`; `envelope_documents.sha256` | — |
| `imported_contract` | `contract_imported_records` | `contract_imported_records.sha256` | `bytes_purged_at` set: retention removed the bytes |
| `contract_import_upload` | `contract_import_uploads` whose bytes arrived | `contract_import_uploads.sha256` | consumed (the bytes are the imported record's, checked there); expired unused (removed, row and file, by `esign:contracts:prune-uploads` after the grace period) |
| `branding_logo` | `workspace_brandings.logo_storage_key`, on the documents disk | `workspace_brandings.logo_sha256` | — |
| `published_artifact` | `artifacts`, read by the artifact verifier (seal included), soft-deleted and held envelopes included | `artifacts.sha256` | `envelopes.purge_decided_at` set (even if `deleted_at` was cleared since); unpublished |

Every exemption is a column written by the code that removed, or will remove, the bytes;
nothing is inferred from what happens to be missing in the bucket, or from how long ago an
envelope was soft-deleted. The per-class line reports how many references each exemption
skipped — `published_artifact` included, although the artifact verifier reads that class — and
a successful drill ends by saying how many references it did not read, so a skip never reads
as a pass. One
object can belong to several classes (a template's review revision is also a document
revision): it is read once, and a loss fails every class that retains it.

#### Missing artifacts of a soft-deleted envelope

A soft-deleted envelope whose blob purge has not been decided (`envelopes.purge_decided_at` is
null) still owns its artifacts: inside the grace period the soft delete can be undone, and a
hold or a contract correction keeps the bytes past it. So the drill reads them, and a missing
or changed one fails it. The finding names the artifact and the envelope and adds
`[envelope soft-deleted at … with no purge decided, …]`, and the drill prints an explanation.

From the restored rows alone, a missing object there has two possible causes, and the drill
cannot tell them apart:

- **It was lost**, the ordinary failure this drill exists to catch.
- **A purge removed it that the restored database does not record.** The database dump
  predates the purge's decision while the object-store copy postdates its deletes (the two are
  backed up on different schedules), or the purge ran on a release from before decisions were
  recorded in `purge_decided_at`.

The drill does not guess, and it changes nothing: it writes no `purge_decided_at` or
`purge_completed_at`, and there is no option to ignore soft-deleted envelopes. Resolve it one
of two ways:

1. **Restore the objects from a matching backup.** Use an object-store copy taken with, or
   before, the database dump (a versioned bucket can return the version current at the dump's
   time), and run the drill again. This is the answer for a straddled backup.
2. **Reconcile against the purge's own record, as a reviewed change.** The blob purge writes a
   `retention.artifact_blobs.purged` audit event naming the envelope and every digest it
   destroyed, and newer releases a `retention.artifact_blobs.purge_decided` event first. If, and
   only if, such an event in the *production* audit trail names this envelope and these digests,
   the bytes were removed on purpose. Record that conclusion in your drill notes; correcting
   `purge_decided_at` on production to match is a separate, reviewed data change, never a step
   of the drill.

An envelope with neither a matching backup nor a purge event has lost the agreement's bytes.

`--skip-artifacts` compares the manifest only and reads no stored object at all. It is for a
quick check on a very large corpus and it says on screen that the documents were not
checked. A drill that always uses it has not verified a backup.

### 4. Spot-check by hand

Automation cannot tell you the document is the right document.

```bash
php artisan esign:artifacts:verify --since=-90days   # narrower, faster, same check
```

Then pick two or three completed envelopes and, in the drill environment, export their
evidence and open the executed PDF. Confirm the signature panel validates in a reader, the
completion report names the parties you expect, and `evidence.json`'s digests match the
files in the bundle. `EvidenceExporter::bundle()` produces all of that with a
`manifest.json`.

### 5. Write down what happened

Date, the backup's timestamp, what the two checks reported, how long the restore took, and
anything you had to do by hand. The last one is the valuable part: every manual step is a
step that will be forgotten in an emergency, and the drill exists to turn it into a script.

A drill of a deployed backup is also the evidence for the release gate CI cannot provide
([`release-gates.md`](../security/release-gates.md), gate 14). Record it in a form that can be
published:

| Field | What to write |
|---|---|
| Backup | When it was taken, and an identifier that names it without revealing where it lives (a dump file's SHA-256 works) |
| Application | The commit the drill ran, and the commit the backed-up instance was running |
| Documents | Local disk or object store; for an object store, whether the copy was taken with the dump or on its own schedule |
| `esign:restore:verify` | Exit code; the manifest comparison's result; objects checked and exempted, per class |
| `esign:artifacts:verify` | Exit code; artifacts checked; any finding, with the envelope it names |
| Failure checks | That removing or corrupting one retained artifact failed the drill, including one of a soft-deleted envelope with no purge decided |
| Findings | Every mismatch between the database and the documents, and how it was resolved. An unexplained missing artifact is a failed drill, not an exemption. |
| By hand | Every step that was not in this runbook |

Leave out keys, credentials, hostnames, bucket names and anything from the restored documents.

Then destroy the environment. It holds a full copy of production.

## The drill in CI

The `cpanel-e2e` job ([`ci.md`](ci.md), `scripts/e2e/cpanel-smoke.sh`) runs this runbook on every
backend or frontend change, against an install of the release bundle that has just completed one
agreement:

1. **Backup**, while cron keeps running: `mysqldump` as above, `esign:backup:manifest` beside it,
   `rsync -a` of `storage/app/documents`, and `.env` into a separate directory. The job waits for
   the queue to drain first, because the comparison is exact and a backup taken mid-activity
   differs by whatever happened between the dump and the manifest.
2. **Destroy** the live database, documents directory and install.
3. **Restore** into a fresh unpack of the same bundle, configured as in step 1 of the drill: another
   database (`esign_drill`), `APP_ENV=drill`, `ESIGN_RESTORE_DRILL=1`, no queue worker, the seal
   certificate registered through `ESIGN_SEAL_RETIRED_KEYS` and no private key.
4. **Verify.** With the database restored and the documents not yet, `esign:restore:verify` must
   fail and name the missing objects. With both restored it must pass, `esign:artifacts:verify`
   must pass, and the executed PDF must download through the facade with its recorded digest.

What it does not cover: a backup of a production deployment, an object-store (S3) bucket copy
rather than a local directory, and a restore at any realistic size.

## What a drill has told you, and what it has not

It tells you the dump is complete and loadable, every retained object of every class is
present and intact (only material retention removed on purpose excepted), the digests still
agree, and the seals still validate.

It does not tell you how long a real restore takes under load, whether your credentials for
the off-host copy still work (test that separately — expired credentials are the classic
finding), or whether the *most recent* backup is good. A drill validates the backup you
restored, and the one taken last night is a different backup.

## Related

- [`retention.md`](retention.md) — deletion policies, legal hold, integrity verification.
- [`seal-key-management.md`](seal-key-management.md) — rotation, expiry, compromise.
- [`health.md`](health.md) — the readiness probes, including `artifact_integrity`.
- [`docs/BLOB_STORAGE.md`](../BLOB_STORAGE.md) — the deploy-exclude rule and why nothing
  presigns.

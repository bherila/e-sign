# Finalization and artifact publication

How a signed envelope becomes a published, verifiable executed agreement — and what happens
when that goes wrong half way through.

Issue [#28](https://github.com/bherila/e-sign/issues/28). The rules are
[`docs/ARCHITECTURE.md`](../ARCHITECTURE.md) ("Artifact publication", invariants 5 and 6) and
[`docs/HANDOFF.md`](../HANDOFF.md) sections 8 and 12.

## The problem this shape exists to solve

The database and the object store cannot commit together. Any design that pretends otherwise
ends up in one of two states after a badly timed crash: a completed envelope whose PDF is not
there, or a PDF nobody can find because no row points at it. The first is a lie told to a
signer; the second is a document lost.

So the work is staged, and the stages are arranged so that **every crash point leaves a state
that is either correct or visibly incomplete**. There is no window in which the system claims
completion it cannot back up.

## How finalization starts

Three things, in order of how often each one is what happened
([issue #94](https://github.com/bherila/e-sign/issues/94)).

**The trigger.** `App\Domain\Evidence\Finalization\FinalizationTrigger` is an
`EnvelopeEventSink`, composed into the container's sink alongside the audit store and the
webhook outbox by `EvidenceServiceProvider`. When the state machine publishes
`signing_request.recipient.signed` **and** the envelope it publishes it for is now
`finalizing`, it dispatches `FinalizeEnvelope` with `->afterCommit()`. That pair is the exact
condition: the event alone fires for every acceptance, and the state is already committed by
the time the sink is called, so nothing has to recount outstanding recipients.

`afterCommit()` is not a detail. The sink is called *inside* the acceptance transaction, and a
worker that could see the job before that transaction commits would find an envelope that is
not `finalizing` — or, if the acceptance rolled back, one that never was. Everything else in
the sink is a database write; this is the one member that is not, which is why it is last in
the composite and why its single side effect is deferred.

**The resume sweep.** `esign:finalization:resume`, every five minutes in `routes/console.php`
with `withoutOverlapping()`. A dispatch is not a guarantee of execution: a worker can be killed
before it starts the job, a `jobs` table can come back from a backup without it, a queue can be
purged during an incident. Nothing further ever happens to an envelope in `finalizing`, so no
later transition would notice. The sweep re-dispatches any envelope that has been waiting
longer than `esign.finalization.resume_after_minutes` (default 10) — measured from its newest
`finalization_runs` row, or from the envelope itself if there is none. It is a prompt, not an
authority: a second attempt on an envelope a worker is quietly still sealing loses the
compare-and-swap in step 3 rather than doing any harm.

It deliberately never touches `finalization_failed`. That state is a *visible* failure an
operator retries on purpose (`retryFinalization()` plus a fresh dispatch); sweeping it would
turn one legible failure into a new one every five minutes.

It does give up on an envelope whose attempts keep dying, and moves it *to*
`finalization_failed`; see [Attempts that never finish](#attempts-that-never-finish).

**The `finalization_backlog` readiness probe.** Counts exactly the set the sweep would
re-dispatch, so the two cannot disagree — both read
`App\Domain\Evidence\Finalization\StalledFinalizations`. Any waiting envelope is a `warn`;
more than ten, or one that has waited an hour, is a `fail`. A backlog that survives into the
next scrape means the sweep itself is not running, or the work is not being picked up. See
[`docs/operations/health.md`](../operations/health.md).

## The four steps

`App\Domain\Evidence\Finalization\EnvelopeFinalizer` is the whole of it. The queued entry
point is `App\Domain\Evidence\Finalization\Jobs\FinalizeEnvelope`.

```
1. lock envelope ─ require finalizing ─ allocate generation ─ capture immutable input ─ run(started)
                                         (transaction commits; the lock is released)
2. render ─ seal ─ validate ─ hash ─ upload ─ READ BACK and compare digests ─ run(rendered→uploaded)
                                         (no lock held; this is the slow part)
3. lock envelope ─ re-check state, generation, and that nothing is published ─ insert artifact
   rows ─ markCompleted() ─ run(published)   (one transaction; the completion event is in it)

4. any failure after step 1 ─ run(failed, redacted) ─ markFinalizationFailed() ─ publish nothing
```

### Step 1 — capture under the lock

`EnvelopeFinalizer::begin()`, `FinalizationInput::capture()`.

The envelope row is locked, its state must be `finalizing`, a new `generation` is allocated,
and everything the render will need is copied out: the document revision and its digest, the
field-schema digest, one digest per stored field value, the material-values digest, the
assurance level, and every attestation with its chained digest. A `finalization_runs` row is
written in state `started`.

The capture is the reason a concurrent edit cannot change a document between the moment it is
sealed and the moment it is published. It is also what makes recovery decidable: two attempts
with the same snapshot digest were rendering the same document from the same evidence.

The *values themselves* are not persisted on the run row — only their digests. A signature
value is a captured image, and copying it into an operational table would put it somewhere it
does not need to be. They are re-read from `envelope_field_values` when a render is needed,
which is safe because they are frozen by then; if anything did move, the recomputed snapshot
digest differs and nothing is reused.

An uploaded workspace logo is read once from private storage during capture and verified
against its stored SHA-256. Only `brand_logo_sha256` enters the snapshot; image bytes stay in
memory. The report embeds those bytes in a 144-by-48-point maximum box, retaining aspect
ratio, before the same report is appended and sealed. No remote image is fetched. A missing
or digest-mismatched configured logo refuses finalization: restore it or remove that branding
setting before retrying. Capture records an unavailable marker so this refusal goes through
the existing persisted failure path: a failed run, its remedy, and a `finalization_failed`
envelope visible under Needs attention. A changed or removed logo changes the recovery input, preventing
reuse of an older attempt's report. Without a logo the existing snapshot shape is preserved.
Completed artifacts remain immutable, including their original logo, after branding changes.

### Step 2 — render, seal, validate, upload, read back

`EnvelopeFinalizer::prepare()`, outside any lock. Holding a row lock here would block the
transitions that ought to be able to race with it, and sealing at B-T involves a network round
trip to a timestamp authority.

1. The reviewed revision's bytes are read and re-hashed against the digest the envelope froze.
   Everything downstream asserts the document was built from exactly those bytes.
2. `CompletionReport::build()` assembles the report's content;
   `CompletionReportDocument::render()` turns it into a standalone one-page PDF.
3. `ExecutedDocumentRenderer::render()` draws every field value on the reviewed revision at its
   own native rectangle and appends the completion report as the last page, through
   `App\Domain\Preparation\Contracts\PdfAssembler`. The same report bytes are published
   separately, so the page bound into the agreement and the published report cannot disagree.
4. `EvidenceDocument::sealBinding()` computes the digest the seal will commit to: the part of
   the evidence document that exists before there is a seal
   ([The evidence is bound into the seal](#the-evidence-is-bound-into-the-seal)).
5. `PdfSealer::seal()` writes that digest into the document's XMP metadata and applies the
   service seal at the envelope's assurance level. It fails closed: a level that cannot be
   reached is an exception, never the level below.
6. `ArtifactValidator::validate()` re-reads the produced bytes. Publication is refused unless
   the artifact's *own* properties reach the requested level. "The backend was asked for
   profile X" is not evidence that the bytes reach profile X. `EvidenceBinding::readSigned()`
   then requires the requested binding, exactly once, inside the byte range the validator
   reported and verified the CMS over (`ValidationReport::signedRangeContains()`; the binding
   reader parses no `/ByteRange` of its own); a sealed PDF without it is not published.
7. `EvidenceDocument::build()` writes the machine evidence, naming the other two artifacts by
   digest and describing the binding in `seal_binding`. The digest is recomputed from the
   bytes just written and must equal the one sealed in, or nothing is published.
8. Each artifact is stored through `ArtifactStore::putVerified()`, which writes, **reads back
   through the same storage adapter, and re-hashes**. A driver returning true means it accepted
   the bytes, not that they are retrievable.
9. `finalization_runs.outputs` is written. That column is the durable-bytes signal: it exists
   only after every object was stored *and* verified.

### Step 3 — publish

`EnvelopeFinalizer::publish()`, in a new transaction. The envelope is locked again and three
compare-and-swap guards are checked:

- the state is still `finalizing`;
- this run's generation is still the highest for the envelope;
- no artifact row exists for the envelope yet.

Then the `artifacts` rows are inserted with `published_at`, and
`EnvelopeStateMachine::markCompleted($executedArtifactPublicId)` runs **inside the same
transaction**, publishing `signing_request.completed` through the event sink. The state change,
the artifact rows, and the completion event are one atomic fact.

Losing one of those guards is a correct outcome, not an error. `PublicationSuperseded` is
handled separately from a real failure precisely so a superseded attempt does not push a
completed envelope into `finalization_failed`.

There is also a database-level backstop: `artifacts` has a unique key on
`(envelope_id, kind, slot)` (`slot` is 0, or a set member's position for `executed_document`),
and rows are only ever inserted in this transaction.

### Step 4 — failure

The run is marked `failed` with a redacted, length-capped error, and
`markFinalizationFailed()` puts the envelope in `finalization_failed` — visible, retryable,
and never `completed`. An `IllegalTransition` here is expected rather than exceptional: the
envelope may already have been moved by something else, and its current state is then the
legal outcome.

Errors are redacted with the same `TextRedactor` the delivery modules use. A finalization error
can name a storage key (which contains a digest), a certificate subject, or a TSA endpoint.

## Recovery

| Crash point | What is left behind | What the retry does |
|---|---|---|
| before step 1 commits | nothing | the envelope is still `finalizing`; `esign:finalization:resume` dispatches again |
| during render or seal | run `failed`, no objects | re-renders from the same immutable input |
| after upload, before publish | run `failed` **with `outputs`**, objects in storage, no rows | **republishes those exact bytes** |
| after publish commits | everything | step 1 refuses: the envelope is no longer `finalizing` |

Retrying is `EnvelopeStateMachine::retryFinalization()` followed by a fresh dispatch — an
explicit decision, which is why the job sets `tries = 1`. An automatic queue retry would find
the envelope no longer `finalizing` and fail again for a different, more confusing reason.

### Attempts that never finish

A worker that runs out of memory, is killed, or reaches the job's 600-second timeout throws
nothing. Step 4 never runs, the envelope stays `finalizing`, and the attempt's run is left
`started`, `rendered` or `uploaded` with no `finished_at`: an attempt that ended without a
result. The resume sweep re-dispatches it, which is right for a crash that will not repeat and,
before issue #299, sent an envelope that needs more memory than the worker has into the same
exhaustion every ten minutes, indefinitely.

`App\Domain\Evidence\Finalization\AbandonedAttempts` bounds that. Before the sweep
re-dispatches an envelope, it reads the envelope's newest runs under the envelope lock. If the
last `esign.finalization.max_abandoned_attempts` of them (`ESIGN_FINALIZATION_MAX_ABANDONED_ATTEMPTS`,
default 3) all ended without a result, it closes each out as `failed` (its error says it ended
without a result; any `outputs` are kept for the retry to reuse) and calls
`markFinalizationFailed()` with a reason starting `attempts_exhausted`. That is the same
transition step 4 takes, so the same sink records it once: the `esign.envelope.finalization.failed`
audit event and webhook carry the reason, and the workspace owners get the usual alert. The
envelope is not dispatched again.

- **An attempt that is still running never counts.** The newest run must have started before
  both the resume window and the job's timeout (`FinalizeEnvelope::TIMEOUT_SECONDS`); a worker
  that enforces the timeout has stopped the job by then, because its clock starts before the run
  row is written. A deployment with a shorter resume window still has the slow attempt
  re-dispatched, as before, but not failed.
- **An attempt that finished never counts**, whether it published, failed visibly, lost a race,
  or failed transiently and was left for the sweep. Only attempts in a row count, so one with a
  result in between starts the count again; so does an operator's retry, because giving up closed
  the dead runs out.
- **A worker that was alive after all** and reaches step 3 afterwards finds the envelope
  `finalization_failed` and publishes nothing; one that published first left it `completed`, and
  the sweep, re-checking under the lock, does nothing. Exactly one of the two outcomes is ever
  published.
- **A job lost before step 1 committed** leaves no run and does not count. It cost nothing, and
  the sweep keeps re-dispatching it as before.

No schema change: the count is read from `finalization_runs` as it already exists, so the
previous release runs unchanged beside it.

The republish path re-derives each key from its own digest, confirms every object is still
present, and re-hashes it before publishing. It does not re-seal: a second seal would burn a
second timestamp, write a second set of objects, and give the agreement a different digest from
the one the crashed attempt had already proved durable.

## Storage, staging, and the pruner

Keys are content-addressed and scoped by workspace and envelope
(`App\Domain\Evidence\Finalization\Artifacts\ArtifactStorageKey`):

```
envelopes/{workspace public id}/{envelope public id}/{kind}-{sha256}.{pdf|json}
```

Different bytes are a different key, so a write can only replace an object with itself. "New
artifact keys only" is a property of the layout rather than a rule anyone has to remember.

**There is no separate staging prefix, deliberately.** An object uploaded in step 2 already
sits at the key it will be published under; what makes it *staging* is that no row points at
it. That is a fact `esign:artifacts:prune-staging` can check, whereas "in a staging folder"
would be a convention it would have to trust.

```bash
php artisan esign:artifacts:prune-staging                       # dry run, reports only
php artisan esign:artifacts:prune-staging --older-than=7d --apply
```

Four rules, each because its absence deletes evidence:

1. **Set membership, not age.** An object is a candidate only when no `artifacts` row names its
   disk and path. Age is a second filter on candidates, never the test itself.
2. **Read through the query builder**, so no model scope can hide a row and condemn its bytes.
3. **A minimum age**, because an object exists before the row that references it — that is the
   whole shape of the staged publication. Seven days by default, far longer than any
   finalization takes.
4. **Dry run by default.** `--apply` is required.

The prefix is enumerated in code and is never taken from the caller. Completed evidence is
never garbage-collected by prefix age, and `artifacts` rows refuse both update and delete.

## What each digest covers

Stated here, in `evidence.json`'s own `covers` fields, and in the export manifest — because a
digest whose subject is unstated proves nothing.

| Digest | Covers |
|---|---|
| `document_sha256` | the complete bytes of the reviewed document revision, as retained, and as every attestation binds it — **not** the executed PDF. For a document set of two or more, the **set digest** instead: SHA-256 of the canonical `esign.document_set.v1` encoding of every member's review digest in order ([document-sets.md](../preparation/document-sets.md#what-an-acceptance-binds)) |
| `document_sha256:<position>` | document sets only: the complete bytes of that member's reviewed revision, as retained |
| `field_schema_sha256` | the canonical JSON of the field schema copied onto the envelope at creation, with its anchors resolved at send — the form every attestation binds. Recompute it with the reference (PHP) canonical form, `FieldSchemaDocument::canonicalJson()`: for a 1.0 schema a JavaScript encoder can spell a number differently ([field-schema.md](../preparation/field-schema.md#precision-is-refused-from-11-and-rounded-in-10)) |
| `material_values_sha256` | the canonical encoding of the shared agreement content only; signer-specific values are excluded by design |
| `field_value_sha256:<id>` | the canonical JSON encoding of one stored field value |
| `attestation_sha256:<id>` | one acceptance: envelope and recipient ids, the document/schema/material digests, the consent version displayed, the session it was given in, the server acceptance time, the verification method, minimized client evidence, and the previous acceptance's digest. Under `esign.attestation.v2` the session and client evidence enter as their SHA-256 digests (`session_ref_sha256`, `client_evidence_sha256`); under `esign.attestation.v1` (rows written before v2) as the raw values, which are not exported — see [Verifying an export offline](#verifying-an-export-offline) |
| `artifact_sha256:executed_pdf` | the complete published bytes of the sealed executed PDF, computed **outside** that PDF |
| `artifact_sha256:completion_report` | the complete published bytes of the standalone report |
| `artifact_sha256:executed_document:<position>` | document sets only: the complete published bytes of that member's own sealed copy |
| `seal_certificate_sha256` | the DER of the certificate the CMS verified against |
| `seal_binding.sha256` | the part of `evidence.json` that exists before sealing, under `esign.seal-binding.v1` ([below](#the-evidence-is-bound-into-the-seal)); the same value is inside the signed byte range of every sealed PDF |

An object store's ETag is never any of these. An ETag is a transfer checksum whose algorithm
depends on how the object was uploaded; `EnvelopeFinalizationTest` greps the whole of `app/`
for the word and fails if it appears.

The evidence document's own digest is not inside it, and the executed PDF's digest is not on
the completion page bound into that PDF. Both would be self-referential. For the same reason
the digest sealed into the PDF is over a defined part of the evidence, not all of it: the part
that names the sealed PDF cannot be committed to by that PDF's own seal.

## Three timestamps, kept apart

| Fact | Where | Whose clock |
|---|---|---|
| acceptance | `recipient_attestations.accepted_at`, `timestamps.acceptance[]` | this server, when assent was recorded |
| sealing | `timestamps.sealing.sealed_at` | this server, when the seal was applied |
| timestamp token (B-T only) | inside the CMS | an external authority, and only as far as it is trusted |
| publication | `artifacts.published_at` and the `signing_request.completed` audit event | this server, when the rows committed |

`timestamps.publication` in `evidence.json` is deliberately `null`, with the reason stated in
the file: the document is written and durably stored *before* publication, so a publication
time inside it would be a prediction.

## The artifacts

Three for every envelope, plus one `executed_document` per member when the envelope is over a
document set of two or more ([document-sets.md](../preparation/document-sets.md#what-finalization-publishes)):

| Kind | Format | What it is |
|---|---|---|
| `executed_pdf` | PDF | the reviewed revision with every field value drawn on it, the completion report appended, sealed under the service certificate |
| `executed_document` | PDF | document sets only, one per member (`slot` = its position): that document's pages with its fields drawn, the completion report appended, sealed and validated like `executed_pdf` |
| `completion_report` | PDF | the same report content on its own, for a reader who should not have to open the agreement |
| `evidence_json` | JSON | the canonical machine record: `evidence_version: 2` (`esign.evidence.v2`), every digest and what it covers and whether it can be recomputed offline, the attestation chain, the canonical field schema and material values, the distinct timestamps, an explicit list of limitations, and (`seal_binding`) the digest sealed into the PDFs with what it does and does not cover. Agreements finalized before v2 keep the `evidence_version: 1` file they were published with, and agreements finalized before the seal binding keep their v2 file without `seal_binding` |

The completion report is labelled, in as many words on the page itself, as a report and **not**
a certificate. It says the people named provided electronic signatures and assent and that the
service then sealed the result under its own organizational certificate; it makes no eIDAS
advanced or qualified claim.

## Getting evidence back out

- `ArtifactDownloader::stream()` streams one artifact through the application with a content
  type fixed by its kind and a filename built from the envelope title as an ASCII slug plus a
  digest prefix. Nothing presigns; an unpublished artifact is refused.
- `EvidenceExporter::bundle()` writes a ZIP containing the original upload, the reviewed
  revision, the executed PDF, the evidence JSON, the completion report, the seal certificate
  chain, the validation report, and a `manifest.json` listing every file with its SHA-256 and
  what that digest covers, and `manifest.json.p7s`, the manifest's signature (below).
- The bundled `seal-certificate.pem` is the certificate the executed PDF was sealed under,
  resolved by the artifact's recorded `seal_key_id` through `SealCertificateDirectory` and
  included only when it hashes to the recorded `seal_certificate_sha256` — never the active
  seal configuration, which after a rotation is a different key. When that certificate is not
  available here (the key id is not configured, its file is unreadable, or the configured file
  is a different certificate) nothing is substituted: the archive carries
  `seal-certificate-unavailable.txt` naming the key id, fingerprint and reason, the manifest
  records `seal_certificate_included: false` and repeats the reason in `notes`.

Neither has a route. The HTTP surfaces own their own authorization and call these once a policy
has run.

### The export manifest is sealed

Without a signature, anyone holding the ZIP could edit a member, re-list its digest in
`manifest.json`, and the export would still agree with itself. So `manifest.json.p7s` is a
detached CMS (PKCS #7) `SignedData`, DER, over the exact bytes of `manifest.json` as they sit in
the archive (`ManifestSealer`). The signature carries the signing certificate and any configured
chain. It cannot be listed in the manifest it signs, so it is the one member `files` does not
name.

- **Which key.** The seal key active **at export time**, read through the same `SealMaterial`
  gate and `esign.seal` configuration the PDF sealer uses, not the key that sealed the executed
  PDF. An export is written now, and after a rotation the retired key's private half may be
  gone (only its certificate is kept, for verification). The manifest therefore names two keys:
  `seal_key_id` / `seal_certificate_sha256` for the PDF seal, as the artifact recorded them,
  and `manifest_seal.seal_key_id` / `manifest_seal.certificate_sha256` /
  `manifest_seal.certificate_subject` for the manifest signature. The signature covers both.
- **How.** `openssl_cms_sign()` with `OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY`, from the same
  PEM key and certificate the PDF seal uses. No second key exists. tc-lib-pdf, which builds the
  PDF seal, signs a PDF byte range and cannot sign arbitrary bytes. The message digest is
  OpenSSL's default (SHA-256), whatever `ESIGN_SEAL_DIGEST_ALGORITHM` says. The private key is
  passed to OpenSSL in memory and never written to disk. The signature is read back and verified
  against the configured certificate before the export is finished.
- **With no usable seal key.** This covers a development or test deployment with no seal
  configured, and a production key that has expired or no longer matches its certificate. The
  PDF seal refuses that material and never skips silently. The export cannot refuse the same
  way, because it is how parties get intact evidence back, so it is still written and says what
  happened: `manifest_seal` is `{"sealed": false, "reason": ...}`, one entry in `notes` starts
  "This manifest is NOT sealed" and gives the reason, and there is no `.p7s`. The reason is the seal material's
  own refusal and never names a filesystem path. Once a key *is* usable, failing to sign fails
  the export: a manifest that already names its signer is never shipped without the signature.

What it establishes, and what it does not: the manifest, and through its digests every file it
lists, has not changed since export unless someone with the service seal key changed it. It is
still **the service vouching for itself**. The same service wrote the evidence, the manifest and
the signature, and could have written and signed a different, equally consistent set. A sealed
manifest is not an independent witness, and a party who does not trust the service's copy of
the evidence has no more reason to trust its signature over its own list of it.

### Copy recipients stay in the export, on purpose

`field_schema.canonical_json` in `evidence.json` carries every recipient as prepared, copy
recipients included, with their names and email addresses. This is deliberate. The export goes
to the sender and the parties, who already see who was copied. And every acceptance binds
`field_schema_sha256`, which is SHA-256 over exactly that canonical JSON, so removing or masking
the copy recipients would mean the field-schema digest could no longer be recomputed from the ZIP.

## Verifying an export offline

An export is meant to be checkable by someone who has the ZIP and nothing else: no database, no
application, no account. `esign.evidence.v2` carries every non-secret input a digest needs, and
says explicitly which digests still need records only the service holds.

```bash
php scripts/verify-evidence.php evidence-export.zip          # or the directory it was extracted into
php scripts/verify-evidence.php evidence-export.zip --json   # machine-readable, with each recomputed digest
php scripts/verify-evidence.php evidence-export.zip --require-sealed   # fail unless the manifest seal passes
```

The script is plain PHP (the `zip` extension for an archive, none for a directory, and the
`openssl` extension for the manifest signature), loads no Composer autoloader, and boots no
application. It reproduces the application's canonical encoding
(`CanonicalValue`: `json_encode` with `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`), and
`OfflineEvidenceVerifierTest` runs it as a separate process against bundles the real exporter wrote
and holds it to the digests the application computed. Each check prints `PASS`, `FAIL`,
`NOT-RECOMPUTABLE`, `NOT-SEALED` or `NOT-PRESENT` with its reason; the exit code is 0 when nothing
failed, 1 for unreadable input, 2 when any check failed. `NOT-SEALED` (the manifest) and
`NOT-PRESENT` (the seal binding of an agreement finalized before it existed) are not failures.
`--require-sealed` combines with `--json` and adds one check ([below](#requiring-a-sealed-manifest)).

### The manifest seal check

`manifest-seal` checks the detached signature in `manifest.json.p7s` over the bytes of
`manifest.json` exactly as found in the export, then checks that the certificate that signed it
has the SHA-256 the manifest records in `manifest_seal.certificate_sha256`. The same check can be
made with stock OpenSSL:

```bash
openssl cms -verify -binary -inform DER -in manifest.json.p7s -content manifest.json -noverify \
  -signer signer.pem -out /dev/null
openssl x509 -in signer.pem -noout -fingerprint -sha256   # compare with manifest_seal.certificate_sha256 (colons aside)
```

| Result | When |
|---|---|
| `PASS` | the signature verifies and its signer is the recorded certificate |
| `FAIL` | the signature does not verify (the manifest was edited, including to re-list an edited member), or it was made by a different certificate, or the manifest says it is sealed and the `.p7s` is missing, or a `.p7s` sits beside a manifest that does not record a seal |
| `NOT-SEALED` | no `.p7s` and the manifest says it is unsealed (with the reason it gives), or the export predates manifest sealing. Not a failure, and not reassurance: nothing then detects a consistent rewrite, except of the evidence bound into the PDF seal (`seal-binding`) |
| `NOT-RECOMPUTABLE` | the PHP running the script has no `openssl` extension |

What it does **not** establish: trust in the signing certificate. Like the rest of the script, it
does not build a path to any root, and it says nothing about the PDF seal (that is
`seal-binding`). The chain the service configured is inside the `.p7s` for a relying party who
wants to judge it against their own anchors. A `NOT-SEALED` result is also what an export looks like after someone deletes the
`.p7s` and edits `manifest_seal` to match, so a reader who received an export from a deployment
that seals should expect `PASS`, and should say so with `--require-sealed`.

### Requiring a sealed manifest

By default `NOT-SEALED` and `NOT-RECOMPUTABLE` are not failures, because an honest export from a
deployment with no seal key, or one from before manifests were sealed, reads exactly like that.
The same reading lets a stripped signature through: delete `manifest.json.p7s`, set
`manifest_seal.sealed` to `false` (or delete the `manifest_seal` block), and every check that is
left still passes.

`--require-sealed` closes that for a reader who expects a sealed export. It adds a
`require-sealed` check that passes only when `manifest-seal` is `PASS`; when `manifest-seal` is
`NOT-SEALED` (no `.p7s`, a manifest that says `sealed: false`, or no `manifest_seal` block),
`NOT-RECOMPUTABLE` (no `openssl` extension to check it with) or `FAIL`, `require-sealed` fails and
the run exits 2. `manifest-seal` keeps its own status and reason, so the report still says which
it was, and the text output ends with a line saying the run failed because the seal was required.
Without the flag nothing changes: no extra check, the same statuses, the same exit code.

### What it recomputes

| Check | From |
|---|---|
| `file:<name>` | each member's SHA-256 and size against `manifest.json`; a member the manifest does not list fails (except `manifest.json.p7s`, which the next check accounts for) |
| `manifest-seal` | the detached CMS signature in `manifest.json.p7s` over the manifest's bytes, and its signer against `manifest_seal.certificate_sha256` ([above](#the-manifest-seal-check)) |
| `artifact:<kind>` | each published artifact digest in `evidence.json` against the file in the export |
| `seal-certificate` | the DER SHA-256 of the bundled leaf certificate against `seal.certificate_sha256` (and the manifest agrees) |
| `document_sha256` | `reviewed-revision.pdf`; for a set, each `document-<n>-reviewed-revision.pdf` and then the `esign.document_set.v1` digest over them |
| `field_schema_sha256` | `field_schema.canonical_json`, the exact bytes the digest is over |
| `material_values_sha256` | `material_values.canonical_json`, likewise |
| `field_value_sha256:<id>` | for a material field (text, checkbox, agreement date), its value in `material_values.canonical_json` |
| `attestation_link:<id>` | `prev_attestation_sha256` is the previous entry's digest (null for the first) — for every encoding |
| `attestation_binds:<id>` | the acceptance binds the document, schema and material digests of this export: the ones recomputed above, or, where one cannot be recomputed (no `canonical_json`, or the reviewed revision is not in the export), the digest the export records for it |
| `attestation_sha256:<id>` | `esign.attestation.v2`: the full digest, from the entry's own fields |
| `digest_index` | every index entry repeats the digest recorded in the body, and nothing is missing |
| `seal-binding` | the executed PDF's seal commits to the evidence: the CMS verifies over its `/ByteRange`, its signer is `seal.certificate_sha256`, and the digest inside that range recomputes from `evidence.json` ([below](#the-seal-binding-check)) |
| `seal-binding:executed_document:<n>` | document sets only: the same for each document's own sealed copy |

What v2 adds to the file is chosen to be non-secret. `field_schema.canonical_json` is the form the
sender prepared, and because the digest is over all of it, it carries the recipients as prepared —
names, email addresses and roles, copy recipients included — beside the field definitions; the
attestation chain already names every party who accepted (why copy recipients stay is
[above](#copy-recipients-stay-in-the-export-on-purpose)). `material_values.canonical_json` is the
shared agreement content (text, ticked boxes, the agreement date), all of which is drawn on the
executed PDF. Session references and client evidence appear only as SHA-256 digests.

### What it cannot recompute, and says so

| Digest | Needs | Why it is not exported |
|---|---|---|
| `attestation_sha256` of an `esign.attestation.v1` row | `session_ref`, `client_evidence` | the raw session reference identifies a recipient session, and client evidence is a network address and user agent. A v1 entry carries `recomputable: false` and `privileged_inputs: ["session_ref", "client_evidence"]`; its *link* is still checked |
| `field_value_sha256` of a signer-specific field | `value` | a signature or initials image, or a signer's name, title or company. It is drawn on the executed PDF; it is not exported as data |
| `field_schema_sha256` when `field_schema.canonical_json` is null | `field_schema` | only when the stored schema no longer reproduces its own digest, which the evidence then states in `field_schema.note` |
| everything in an `esign.evidence.v1` file | the envelope record | agreements finalized before v2 carry no canonical schema, material values or attestation encodings. Their files, artifacts, document digest, chain links and index are still checked |

`verification.not_recomputable` lists every such digest in the file itself, and each
`digest_index` entry says `recomputable` and, when false, its `privileged_inputs`. Holding those
records, an operator verifies the same digests in the application with
`AttestationDigest::verifies()`.

### The two attestation encodings

`esign.attestation.v2` is SHA-256 of the canonical JSON object with these keys in this order
(also published as `verification.attestation_encodings` in every v2 evidence file):

```
encoding, envelope, recipient, document_sha256, field_schema_sha256, material_values_sha256,
consent_policy_version, session_ref_sha256, accepted_at, verification_method,
client_evidence_sha256, prev
```

`envelope` is `envelope.id`; `prev` is `prev_attestation_sha256`; every other value is the
`attestation_chain` field of the same name. `session_ref_sha256` is SHA-256 of the session
reference and `client_evidence_sha256` is SHA-256 of the canonical JSON of the minimized client
evidence (`ClientEvidence::minimize()`, so `[]` when there is none). Binding a digest of a value
binds the value, so v2 commits to exactly what v1 did.

`recipient_attestations.encoding` records which one a row used; null is v1, because the column
was added after every v1 row was written. Existing digests are never re-encoded. A chain that
spans the change links normally: the first v2 acceptance's `prev` is the last v1 digest.

### What a clean run does and does not mean

It means the export is internally consistent. With `manifest-seal` passing, it also means the
export has not been altered since it was signed by anyone without the service seal key; without
it (`NOT-SEALED`), only that nothing altered it without also recomputing every digest in it. With
`seal-binding` passing, the bound part of the evidence is also the evidence the PDF was sealed
over, which does not depend on the export being sealed. It does **not** make the attestation chain
an independent witness: the service wrote the chain, the evidence and the manifest, signed the
manifest and the PDF with its own key, and could have written and signed a different, equally
consistent set. The same limitation is in every evidence file. Off-host checkpoints and signer
copies are what would make it one.

It also does not validate the seal as a PAdES signature. `seal-binding` checks that the CMS
verifies over the byte range and who signed it, which is what the binding needs; it does not judge
trust, the PAdES profile or a timestamp. Validate `executed-agreement.pdf` with a PDF signature
validator for that (the `scripts/validate-seal.sh` approach, with the relying party's own trust
anchors).

### The evidence is bound into the seal

The seal and the evidence used to point one way only: `evidence.json` names the executed PDF by
digest, but the PDF, sealed first, said nothing about the evidence, and the export manifest's
signature is made later and by whatever key is active then. Now the seal commits to the evidence
too (`esign.seal-binding.v1`, `App\Domain\Evidence\Finalization\EvidenceSealBinding`).

**The ordering problem, and what it decides.** The evidence records the sealed PDF's SHA-256 and
size, the level the seal was read back at, the timestamp authority and the sealing time. None of
that exists until the seal does, and a digest of it inside the PDF would have to include the
PDF's own digest. So the seal binds the part of the evidence that exists before sealing, and says
exactly which part:

| Bound (in this order) | Not bound, and why |
|---|---|
| `evidence_version`, `encoding`, `envelope` (id, workspace, title, consent version, finalization generation), `document` | `artifacts` entries for `executed_pdf` and `executed_document:<n>`: the sealed bytes' own digest and size, so binding them would be circular |
| `document_set`, without each member's `executed_document_sha256` and `executed_document_assurance_level_reached` | those two member keys, for the same reason |
| `field_schema` (digest and canonical JSON), `material_values` (digest and canonical JSON), `field_values` | `seal`: what the seal turned out to be (level reached, digest algorithm, authority). The CMS names its own signer, which the check compares with `seal.certificate_sha256` |
| `attestation_chain`, every entry in full | `validation_report`, `timestamps.sealing`, `timestamps.publication`, `timestamps.publication_note`: produced by or after sealing |
| the `artifacts` entry of kind `completion_report` (rendered before the seal) | `digest_index` and `verification`: restatements of the body and how to check it; the `digest_index` check holds the index to the body |
| `timestamps.acceptance`, `limitations` | `seal_binding`: it carries the digest |

The digest is SHA-256 of the canonical JSON (`CanonicalValue`)
`{"encoding":"esign.seal-binding.v1","evidence":{...}}`, the `evidence` object holding the members
above under those names (the report entry as `completion_report`, `timestamps.acceptance` as
`acceptance_timestamps`), each copied verbatim from `evidence.json` decoded to objects, `null`
where absent. `evidence.json` repeats the lists in `seal_binding.bound` and
`seal_binding.not_bound` for a reader; the verifier does not take them from there.

**Where it is.** In the document-level XMP metadata (the catalog's `/Metadata` stream, written
uncompressed) of every sealed PDF — the executed agreement and, for a set, each document sealed on
its own — as one `rdf:Description` in the namespace
`https://github.com/bherila/e-sign/ns/seal-binding/1/` with the properties `esignSeal:Encoding`,
`esignSeal:DigestAlgorithm` and `esignSeal:EvidenceDigest`. That stream is in the body of the file,
which the signature's `/ByteRange` covers. The signature is otherwise unchanged: same CMS, same
sub-filter, same byte range, and the artifact still validates in-process, under OpenSSL and under
pyHanko. A PDF reader shows it as ordinary custom metadata.

**How it is produced.** Before sealing, the finalizer builds the evidence document as it will be,
with every value that only sealing produces left empty, and hashes its bound part
(`EvidenceDocument::sealBinding()`). After sealing it requires the binding back from inside the
verified byte range, builds the real evidence document, and recomputes the digest from its bytes.
Any disagreement refuses publication. A retry that republishes an earlier attempt's bytes
republishes a PDF and an evidence file that were checked together. An agreement finalized before
this change keeps the PDF and evidence it was published with: nothing is re-sealed.

**What it supplies.** Alteration detection for the bound evidence that does not depend on the
export: an edited acceptance time, material value, recipient or title in `evidence.json` no longer
matches the digest under the PDF seal, and only someone holding the seal key could seal a PDF to
match. Like every signature this service makes, it is the service vouching for itself and not an
independent witness. It does not bind what it lists as not bound; those values are checked
against the files they describe, or, for the validation report and sealing time, only by the
manifest seal.

### The seal binding check

For the executed agreement (`seal-binding`) and each document of a set
(`seal-binding:executed_document:<n>`), the verifier finds the binding in the PDF and, before it
believes it, requires: exactly one binding in the file, wholly inside the signature's `/ByteRange`;
a `/ByteRange` that starts at byte zero and ends at the end of the file, leaving one hole that is
exactly one hex string (brackets included, hex digits only); a CMS in that hole that OpenSSL
verifies over precisely the bytes outside it (`NOVERIFY`: no trust path); and a signer whose
certificate SHA-256 is the `seal.certificate_sha256` the evidence records — the certificate that
sealed it, which after a rotation is not the key that signed the manifest. It then recomputes the
digest from `evidence.json`.

The script loads no PDF library, so it reads the `/ByteRange` numbers with the same PDF-syntax
step the in-app validator uses. Those numbers are only a candidate: what makes the range
trustworthy is the list above, which OpenSSL proves. A decoy `/ByteRange` appended after the seal
leaves bytes uncovered or has no valid CMS over its bytes; one written inside the file changes
signed bytes; either fails. The authority on the seal as a PAdES signature remains the
independent, library-backed validators in CI (pyHanko and DSS via `scripts/validate-seal.sh` and
`scripts/validate-pades-profile.sh`).

| Result | When |
|---|---|
| `PASS` | all of the above, and the recomputed digest is the one sealed in (and the one `seal_binding.sha256` records) |
| `FAIL` | the bound evidence hashes to something else (it was edited after sealing, or belongs to another agreement); `evidence.json` records a binding the PDF does not carry, or the PDF carries one `evidence.json` does not record; two bindings, or one outside the byte range; the signature does not verify over its range; or the signer is not the recorded certificate |
| `NOT-PRESENT` | the PDF carries no binding, the evidence records none, **and** the same signature checks pass: the `/ByteRange` covers the whole file but one hex hole, OpenSSL verifies the CMS in it over exactly the rest, and the signer is the recorded seal certificate. The agreement was finalized before the binding existed. If the signature does not verify, the result is `FAIL`; if the script cannot check it (no `openssl`), `NOT-RECOMPUTABLE`. So an export whose binding record was stripped, or whose PDF was altered, cannot pass for one from before the binding. Not a failure; such an export still verifies, and only its manifest seal detects a consistent rewrite of `evidence.json`. The completion page sealed into the PDF still prints each attestation SHA-256 to compare by eye |
| `NOT-RECOMPUTABLE` | the export does not contain that PDF, the PHP running the script has no `openssl` extension (whether or not the PDF carries a binding), or the binding is under an encoding this verifier does not know |

## Assurance policy at send time

`SealMaterialAssurancePolicyCheck` is the bound `AssurancePolicyCheck`. It runs the cheap
configuration check (`ConfiguredSealAssurancePolicyCheck` — are the paths set, do the files
exist, is a TSA named) and then `PdfSealer::preflight()`, which constructs the seal material.
Constructing it *is* the gate: an expired certificate, a key that does not match its
certificate, a wrong passphrase, and an unsupported digest algorithm are each a typed
exception. For B-T it also asserts the timestamp authority is configured and passes the
outbound destination policy.

All of it is local — a file read, an OpenSSL parse, a URL and DNS check. No timestamp authority
is contacted, so inviting a signer never waits on a third party. The alternative is discovering
at finalization that the certificate expired last week, after everyone has already signed.

## Capacity

Finalization holds the review bytes of every member, the combined output, each member's output
and each sealed copy at once, and the sealer re-imports the whole document it seals, so its
memory grows with the set. Measured at the admitted ceilings
([`docs/operations/capacity.md`](../operations/capacity.md), issue #280):

- A single document at the per-document ceilings (32 MiB, 500 pages) peaks at about 330 MiB of
  PHP memory, within the shipped Docker `memory_limit` with headroom.
- A document set at the set ceilings (100 MiB, 20 documents, 500 pages in all) peaks at 839–841
  MiB with image-heavy documents and 556–559 MiB with text-heavy ones: it completes under the
  cPanel profile's 1G and under the Docker worker's 1280M (issue #297). At the 512M the Docker
  worker had before, it ran out of memory above about 50 MiB.
- Pages cost more than bytes, so a set is bounded to 1,500 pages at admission (issue #298,
  `ESIGN_DOCUMENTS_MAX_SET_PAGES`): a 1,500-page set of 94 MiB needs 1,028 MiB, under the Docker
  worker's 1280M. Without that bound, 2,000 pages exceed 512M, 4,000 exceed 1G, and from about
  8,000 the read-back of the combined output exceeds the per-read memory budget and the envelope
  ends `finalization_failed`.
- Time is 10–22 seconds at the ceilings and 41 seconds for 3,000 pages on a 4-CPU development
  machine. `FinalizeEnvelope` carries its own 600-second timeout, so the cPanel worker, which
  passes none, no longer applies its default of 60.

A worker that runs out of memory crashes rather than failing: the envelope stays `finalizing`
and the resume sweep dispatches it again, until `esign.finalization.max_abandoned_attempts`
attempts in a row have died that way and it moves the envelope to `finalization_failed`
([Attempts that never finish](#attempts-that-never-finish)). The remaining follow-up (less
allocation) is listed in the capacity document.

## Tests

`tests/Feature/Evidence/EnvelopeFinalizationTest.php` is the release gate.

| Test | Pins |
|---|---|
| `it_publishes_three_artifacts_and_completes_the_envelope` | the happy path, content-addressed keys, `artifact_ref` naming the executed artifact |
| `the_published_pdf_is_sealed_validated_and_verifiable_by_openssl` | the artifact validates, and its CMS also verifies through PHP's OpenSSL binding — a second, independent implementation |
| `the_executed_document_carries_the_field_values_and_the_completion_page` | field values are drawn; the report is the last page and is the published report |
| `the_evidence_document_digests_match_the_published_bytes` | every digest in `evidence.json` is the digest of the bytes that were published |
| `a_failure_while_rendering_publishes_nothing` | crash before upload: run failed, envelope `finalization_failed`, no rows, no objects |
| `a_crash_after_upload_is_recovered_by_republishing_the_same_bytes` | crash after upload: durable bytes and no rows; the retry publishes those bytes and stores nothing new |
| `two_concurrent_attempts_publish_exactly_once` | two interleaved attempts; exactly one publishes, the loser records itself and leaves the envelope alone |
| `an_envelope_that_leaves_finalizing_mid_attempt_is_never_published` | a cancel is refused while finalizing, and an envelope that leaves `finalizing` is never published into |
| `b_t_without_a_timestamp_authority_fails_closed` | a level that cannot be met is an error, never a downgrade |
| `completion_is_published_only_after_every_artifact_reads_back` | the *ordering*, observed with a spy storage adapter and a spy event sink sharing one log |
| `SealBindingTest` (its own file) | the evidence digest sits once inside the signed `/ByteRange` and the seal still validates; what the digest does and does not cover; a sealer that drops the binding publishes nothing; a binding outside the range or written twice is refused |
| `no_application_code_uses_an_etag_as_a_digest` | an ETag never becomes a document hash |

`tests/Feature/Evidence/FinalizationCapacityHarnessTest.php` runs the capacity harness
(`tests/Support/Capacity`) and `scripts/finalization-capacity.php` end to end at a few hundred
kilobytes; the measurements at the ceilings are a manual run (`docs/operations/capacity.md`).
`tests/Feature/Evidence/FinalizeEnvelopeTimeoutTest.php` pins the job's own timeout.
`tests/Feature/Evidence/FinalizationAttemptsBoundTest.php` kills real attempts mid-render and pins
the bound: repeated deaths end in `finalization_failed` with one failure publication and no
further dispatch, a live or slow attempt is never counted, a late worker cannot publish after the
sweep gave up, and a completion or an operator retry after earlier deaths still completes.

`tests/Feature/Evidence/EvidenceDeliveryTest.php` covers the downloader, the export bundle, and
the pruner. `tests/Feature/Evidence/OfflineEvidenceVerifierTest.php` runs `scripts/verify-evidence.php`
against real bundles: a v2 chain recomputes from the export alone and matches the application's
digests, a v1 row still verifies in the application and is reported not recomputable, a v1→v2 chain
links, tampering with one exported field or one member file fails, an edit to bound evidence fails
`seal-binding` even when the manifest is not sealed, an export written before the seal binding
(`tests/Fixtures/evidence/pre-seal-binding-export.zip`, committed as that release wrote it) reports
`NOT-PRESENT` and still passes, while one whose PDF was altered, or a new export whose binding
record was stripped from `evidence.json`, fails `seal-binding`, and with `--require-sealed` a stripped or unsealed manifest, or a
signature the PHP running the script cannot check, fails. `tests/Feature/Evidence/SealKeyManagementTest.php` covers the key-id recording and
the status command. `tests/Feature/Evidence/ArtifactStorageTest.php` covers the key layout and
the read-back refusal.

### Independent validation

`scripts/validate-seal.sh` validates `tests/Fixtures/validation/finalized-executed.pdf` with
pyHanko under the strict `fixture-only` trust mode. That artifact is produced by the whole of
this pipeline — a genuinely signed envelope, field values drawn, completion report appended,
then sealed — rather than by sealing a synthetic input directly, so the external validator sees
what a deployment actually publishes.

It is deterministic in the way that matters (same document, same key, same anchor, same
verdict every run) but not byte-stable: each seal carries a fresh signing time and fresh
document identifiers. That is true of every artifact in that directory, which is why they are
regenerated rather than diffed:

```bash
ESIGN_WRITE_VALIDATION_FIXTURES=1 php artisan test --filter=ValidationFixturesTest
scripts/validate-seal.sh
```

## Related

- [`docs/operations/seal-key-management.md`](../operations/seal-key-management.md) — rotation,
  expiry, compromise.
- [`docs/operations/retention.md`](../operations/retention.md) — legal hold, the three deletion
  policies, and `esign:artifacts:verify`, which re-reads everything this pipeline published.
- [`docs/operations/backups.md`](../operations/backups.md) — what to back up, and the restore
  drill that re-verifies every artifact against its recorded digest.
- [`docs/stage0/sealing.md`](../stage0/sealing.md) — what the sealing path was measured to do,
  and its open gaps.
- [`docs/signing/state-machine.md`](../signing/state-machine.md) — the transitions this module
  drives.
- [`docs/BLOB_STORAGE.md`](../BLOB_STORAGE.md) — why nothing presigns.

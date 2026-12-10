# Runbook: retention, legal hold, and privacy deletion

What this deployment deletes, what it refuses to delete, and what only a human can decide.

Issue [#40](https://github.com/bherila/e-sign/issues/40). The rules are `docs/HANDOFF.md`
section 12 and [`docs/BLOB_STORAGE.md`](../BLOB_STORAGE.md). The code is
`app/Domain/Evidence/Retention/`.

## The one-paragraph version

Three policies, configured separately. Authentication logs and abandoned drafts have finite
defaults and are swept by `esign:retention:run`. **Executed agreements are never deleted
automatically** until an operator sets `ESIGN_RETENTION_EXECUTED_DOCUMENTS_DAYS` to a
reviewed value, and even then an agreement that belongs to a contract still in force is never
a candidate: its window counts from the contract's end. A legal hold on an envelope, or on the
contract it belongs to, overrides every one of them. Deleting an
executed agreement is two passes with a grace period in between, so the decision stays
reversible for thirty days. Erasing a person's contact details never touches their
signature.

## Policies

All four live in `config/esign.php` under `retention`, each with an `ESIGN_RETENTION_*`
environment variable.

| Setting | Default | What it governs |
|---|---|---|
| `auth_logs_days` | `400` | Rows in auth-laravel's `auth_audit_log`: logins, passkeys, 2FA. |
| `abandoned_drafts_days` | `90` | Envelopes in `draft` with a null `sent_at`, and documents no envelope or template version references, as its own document or as a member of its document set. A Firma-facade upload that is never used (issue #182) is such a document; its upload row outlives it with `document_id` cleared. |
| `executed_documents_days` | **`null` — never** | Completed envelopes. Null means no automatic deletion, ever. |
| `purge_grace_days` | `30` | How long a soft-deleted envelope keeps its bytes. |

They are three policies and not one because they protect different things. An
authentication row is operational security history and nothing depends on it. An abandoned
draft went to nobody, so there is nothing to prove about it. An executed agreement is the
instrument, and both parties rely on it.

### Why `executed_documents_days` ships unset

Because only you know the answer. The window comes from the jurisdictions the agreements
were signed under and from whatever retention the counterparties agreed to contractually,
and no default can guess either. `docs/HANDOFF.md` section 12 is explicit: *"Default to no
automatic deletion of executed documents until an operator has configured a reviewed
policy."*

An unset value is therefore not an oversight waiting to be filled in with something
plausible. Setting it is a decision to destroy signed agreements on a schedule, and it
should be recorded somewhere outside this repository — who reviewed it, against what
requirement, and when it is next revisited.

`''`, `0`, and any negative number all read as *unset*, so a half-finished `.env` edit
cannot switch deletion on by accident.

## Commands

```bash
php artisan esign:retention:run --dry-run        # report; change nothing
php artisan esign:retention:run                  # apply exactly what the dry run printed
php artisan esign:retention:purge-blobs --dry-run
php artisan esign:retention:purge-blobs          # remove bytes past the grace period
php artisan esign:contracts:purge-imported       # report imported documents past the window
php artisan esign:contracts:purge-imported --apply

php artisan esign:hold:place   <envelope> --reason="Preservation notice 2026-14"
php artisan esign:hold:release <envelope> --reason="Matter closed"

php artisan esign:privacy:erase-recipient <recipient> --reason="Article 17 request 2026-88"

php artisan esign:artifacts:verify                       # every published artifact
php artisan esign:artifacts:verify --workspace=<ulid> --since=-30days
php artisan esign:artifacts:verify --key-id=seal-2026-a  # one seal key generation
```

`esign:retention:run` and `esign:retention:purge-blobs` prompt for confirmation when
`APP_ENV=production`; pass `--force` for a scheduled run. `--dry-run` and a real run share
one planner, so what the dry run printed is what the real run does — there is no second
code path that could disagree.

`esign:artifacts:prune-staging` is a different command and belongs to finalization, not
retention: it reclaims objects that no `artifacts` row references, and it has never removed
published evidence. See [`docs/evidence/finalization.md`](../evidence/finalization.md).

## What a sweep does, pass by pass

### Authentication rows

Deletes `auth_audit_log` rows older than the window, in chunks of a thousand so the first
sweep on a long-running deployment does not hold locks for minutes. Writes one
`retention.auth_logs.deleted` audit event with the count.

### Abandoned drafts

Two things go, and both are hard-deleted — rows *and* bytes, because a draft nobody sent is
not evidence:

- Envelopes in `draft` with a null `sent_at`, older than the window, together with their
  recipients and stored field values. An envelope that was sent and then cancelled or
  expired is **not** an abandoned draft: it went to somebody and is history.
- Documents older than the window whose revisions no `envelopes.document_revision_id` and no
  `template_versions.document_revision_id` names.

A draft that somehow carries an attestation or a published artifact is skipped whatever its
state says. That combination should be impossible, and "impossible, therefore delete it" is
not a trade the sweep makes.

Rows are deleted before bytes, deliberately. The reverse order can leave a row pointing at
an object that is not there, which is a document lost; this order can leave an object no row
points at, which is a re-run away from tidy.

**A soft-deleted row still counts as a reference.** A document soft-deleted through the UI,
and the review revision of an envelope retention has soft-deleted but not yet purged, are
both protected. This is `docs/BLOB_STORAGE.md`'s rule, and breaking it would make a
reversible soft delete permanent.

The exclusion holds twice: a soft-deleted document is left out of the plan, and the plan is
re-checked against the row as each deletion runs. A dry run is read by a human, and somebody
can press "delete" in the UI while they are reading it — the run they then confirm must not
take that undo away.

A draft is re-checked inside the transaction that deletes it, under its row lock — the lock
`send()` takes — and the final `DELETE` of the envelope row repeats "still a draft, never sent,
same version". A send that commits before the sweep reaches the draft is seen and the draft is
skipped; one that arrives after waits and then finds no envelope. Before this, the check ran
before the transaction opened, and a send committing in between lost the envelope and its
invitations.

### Executed agreements

Only when the policy is set. For each completed envelope whose `completed_at` is older than
the window, which is not under legal hold, and whose contract (if it has one) allows it:

1. A `retention.executed_envelope.deleted` audit event is written, naming **every artifact
   digest** scheduled for destruction.
2. The envelope is soft-deleted. It disappears from every listing, API surface, and
   download.

Both happen in one transaction, so either the trail says an agreement was scheduled for
destruction and it was, or neither happened. The hold, state, and contract checks are repeated
inside that transaction, under the envelope's lock and then its contracts'.

The `artifacts` rows are never touched — the model refuses updates and deletes. After the
purge, the row still records the kind, the digest, the byte length, the seal key id, the
seal certificate digest, and the validation report of an agreement whose bytes are gone.
Retention destroys the document, not the evidence that there was one.

### Agreements that belong to a contract

Every completed envelope becomes a contract with an `original` instrument
([`docs/contracts/README.md`](../contracts/README.md)). An executed agreement is evidence of a
relationship that may still be running, so for an envelope that is an instrument of a
contract:

- **A contract that has not ended keeps every instrument.** While `contracts.ended_at` is
  null the envelope is never a candidate, however old it is. Only the contract's terms end it:
  the status refresh sets `ended_at` when it expires or is terminated, and clears it again if a
  correction puts it back in force. **A contract with no terms recorded, or with no fixed end
  (evergreen), never ends, so its agreements are kept indefinitely**, whatever the policy says
  ([`docs/contracts/README.md`](../contracts/README.md#terms)).
- **The window counts from the contract's end**, not from the envelope's completion. An
  envelope is a candidate only when its own `completed_at` *and* its contract's `ended_at` are
  both older than the window.
- **A legal hold on the contract protects every instrument's envelope**, in the sweep, the
  blob purge and a privacy erasure alike (below).

An envelope that belongs to no contract behaves exactly as before. A sweep reports how many
envelopes it kept because their contract is still in force, separately from held ones.

**Imported documents** — agreements executed elsewhere and imported into a contract — have no
envelope, so the sweep never sees them. `esign:contracts:purge-imported` applies the same rule
to them: never without `executed_documents_days`, never while the contract has not ended or is
held, and otherwise once its `ended_at` is older than the window plus `purge_grace_days` (there
is no soft-delete stage to wait through, so the grace is added to the window). It reports by
default and removes with `--apply`; a PDF that several records share is deleted only with the
last of them; the record of each document, digest included, is kept
([`docs/contracts/README.md`](../contracts/README.md#retention-of-imported-documents)).

The Evidence module asks through a port, `App\Domain\Evidence\Contracts\RetentionAnchors`,
which the Contracts module implements; Evidence never reads a contracts table. The port has
no default binding on purpose: a deployment that lost it would fail loudly instead of
sweeping as though no contract existed.

**Run the contracts backfill before the first sweep after upgrading.** Until
`esign:contracts:backfill` has run, an envelope completed before the upgrade belongs to no
contract and is judged by its completion date alone. The command is scheduled hourly, but an
operator about to run `esign:retention:run` should run it by hand first; see
[`docs/contracts/README.md`](../contracts/README.md#deploying).

### The second pass

`esign:retention:purge-blobs` removes the objects, and only for envelopes soft-deleted
longer than `purge_grace_days`. Nothing else makes an object eligible:

- **Never prefix age.** `docs/HANDOFF.md` section 12 forbids garbage-collecting completed
  evidence by prefix age, and an artifact key carries the envelope's ULID rather than a date,
  so the age of a prefix is not even available to be misused.
- **Never a soft-deleted `documents` row.** A user can soft-delete a document, and a soft
  delete is meant to be reversible.
- **Never a held envelope**, re-checked at the moment the purge runs. The grace period is
  long enough for a preservation notice to arrive during it, which is the point.
- **Never an envelope a contract keeps again**, checked when the plan is made and again at
  the moment the purge runs. If a contract's terms are corrected during the grace period so
  that it is back in force, or ended inside the executed-documents window, the bytes stay and
  the run reports the envelope as kept, with the contract that keeps it. The envelope stays
  soft-deleted; clear `deleted_at` to restore it.

"At the moment the purge runs" is precise: each envelope is decided under its row lock and its
contracts', and the decision is recorded in `envelopes.purge_decided_at` before the first object
is deleted (below). A run that stops part-way — a crash, a storage error — is resumed by the
next one: a decided envelope is planned again whatever it looks like now, and reported as
resuming. Once every object it named is gone, `envelopes.purge_completed_at` is set and the
envelope is not planned again.

Eligibility is inferred from `envelopes.deleted_at` and not from a record that retention was
what set it. Nothing else in the application writes that column — the model's `$fillable`
excludes it and no route or queue job deletes an envelope — so the promise that executed
agreements are never destroyed without a configured policy is enforced by the *first* pass.
A second writer of `deleted_at` would inherit this one. That residual is recorded as finding
B-4 in [`docs/security/review-2026-09.md`](../security/review-2026-09.md); closing it means a
`retention_scheduled_at` column rather than a check here.

**To undo a retention decision during the grace period**, place a hold (which stops the
purge immediately) and then clear `deleted_at` on the envelope row. There is no command for
the second half on purpose: restoring an agreement retention destroyed is not a routine
operation and should leave a trace in whatever you use to run SQL.

Place the hold first, because it is the half that tells you the truth. If the purge has already
decided to destroy the envelope's bytes, `esign:hold:place` is refused and says when
destruction began; the bytes are then gone or going, and only a backup brings them back. If the
hold is placed, nothing will purge the envelope while it stands. Clear `deleted_at` with the
same guard, so the statement changes nothing if a purge decided in the meantime:

```sql
UPDATE envelopes SET deleted_at = NULL WHERE public_id = '<envelope>' AND purge_decided_at IS NULL;
```

One row changed means it is restored. Clearing `deleted_at` on a decided envelope does not stop
the purge: the next run finishes what the decision started.

## How retention and preservation are serialized

Every path that destroys — the blob purge, the abandoned-draft sweep, the executed-envelope
sweep, a privacy erasure, the imported-document purge — and every path that preserves or
changes eligibility — placing or releasing a hold on an envelope or a contract, a correction
that moves a contract's end, sending a draft — follows one protocol. Without it, a purge could
read "not held", a hold could then be placed and report success, and the purge would delete
the agreement anyway.

**One lock order: the envelope's row, then the rows of the contracts it belongs to, in id
order, then instrument rows.** A path takes only the locks it needs, but never in another
order:

| Path | Locks, in order | Then |
|---|---|---|
| Blob purge, deciding one envelope | envelope, its contracts | re-checks deleted, held, kept; records `purge_decided_at` |
| Abandoned-draft sweep, one draft | envelope, its contracts | re-checks draft, never sent, not held; deletes rows |
| Executed-envelope sweep, one envelope | envelope, its contracts | re-checks completed, not held, not kept; soft-deletes |
| Privacy erasure | envelope, its contracts | re-checks not held; rewrites contact data |
| `esign:hold:place` / `esign:hold:release` | envelope | refuses if the purge has decided; writes the hold |
| `send()` and every other state transition | envelope | the state machine's own compare-and-swap |
| `esign:contracts:hold place` / `release` | contract | writes the hold; names what it cannot preserve |
| A term change, and the daily status refresh | contract, then instruments | moves `ended_at` |
| `esign:contracts:purge-imported` | every contract naming the object | re-checks; deletes; marks `bytes_purged_at` |
| `esign:contracts:prune-uploads`, one unused import upload | the upload | re-checks unused and expired; deletes the file only if no kept record or waiting upload names it; deletes the row with the same test |

**Each check is made against the locked rows, and the writes that commit to destruction or
to a hold re-state it.** The purge records
its decision with an `UPDATE ... WHERE` that repeats every predicate — soft-deleted past the
grace period, no hold of its own, no contract holding or keeping it, not already decided — and
proceeds only if exactly one row changed. A hold is written with `WHERE legal_hold_at IS NULL
AND purge_decided_at IS NULL`; the draft sweep deletes the envelope row with `WHERE state =
'draft' AND sent_at IS NULL AND version = <locked version>`. On MySQL and MariaDB the locks
serialize the two sides and the conditions confirm it; on SQLite, where `lockForUpdate()`
compiles to nothing, the conditions are the whole guard. Either way exactly one side wins, and
the loser is told.

**The decision is durable before anything irreversible happens.** Object storage is not
transactional and a delete can be slow, so the purge commits `purge_decided_at` (and a
`retention.artifact_blobs.purge_decided` audit event naming every object) and only then deletes
objects, outside the transaction. If it stops part-way, the next run resumes from the decision
rather than re-deciding, so a hold or a correction that arrived in between cannot make
half-destroyed bytes look kept. `esign:artifacts:verify` and `esign:restore:verify` skip a
decided envelope's artifacts, and only those: their bytes are gone on purpose. A soft-deleted
envelope without a decision is still verified (see [Integrity verification](#integrity-verification)).

**A hold placed after destruction began says so.** On an envelope, it is refused with the time
destruction began, and nothing is written: a placed hold would read as "this agreement is
preserved", and it is not. On a contract, the hold is placed for everything it can still
protect and names, in the command output and in the audit event's `not_preserved`, each
envelope whose purge had been decided and each imported document whose bytes were already
removed.

What this does not change: the hold is still this application's restriction, not the
storage's. A purge that has decided is finished by the next run even if somebody clears
`purge_decided_at` by hand — clearing it only makes the envelope eligible to be decided again.

## Legal hold

```bash
php artisan esign:hold:place 01J... --reason="Preservation notice 2026-14"
php artisan esign:contracts:hold place 01J... --reason="Preservation notice 2026-14"
```

The first holds one envelope. The second holds a contract, and through it the envelope of
every instrument the contract has or later gains; it is stored on `contracts` (same three
columns) and released with `esign:contracts:hold release <contract> --reason=...`. An
envelope held through its contract cannot be released with `esign:hold:release` — the
refusal names the contract — because the hold is the contract's, not the envelope's.

`legal_hold_at`, `legal_hold_reason`, and `legal_hold_by` on `envelopes`. Every deletion
path in the Evidence module consults them, every placement and release writes an audit
event, and both commands require `--reason`.

**Be precise about what it is.** It is *this application's* deletion restriction: a column
the code reads. It is **not** bucket-enforced legal hold and **not** WORM. Garage's
documented S3 implementation has neither Object Lock nor object versioning, and AGENTS.md
forbids describing the storage as though it did. Anyone with database access and a
willingness to write SQL can clear the column.

What the hold does buy:

- No routine path removes a held agreement — not the sweep, not the blob purge, not a
  privacy erasure — and none can overtake a hold that is being placed: placement takes the
  same row lock every destructive path decides under
  ([above](#how-retention-and-preservation-are-serialized)).
- A hold never claims more than it can deliver. Placed on an envelope whose bytes the purge has
  already committed to destroying, it is refused and says when destruction began; placed on a
  contract, it names every instrument it cannot preserve.
- The placement and the release are both on the record, with a reason and an actor.
- Placing a hold twice is refused, so `legal_hold_at` — often the fact that matters, the
  date preservation was first required — is never overwritten.
- Releasing copies every cleared column into the audit event, because after the release the
  row has forgotten it was ever held.

Resistance to a *determined* deletion comes from independently administered off-host copies.
See [`backups.md`](backups.md).

A sweep reports the number of held envelopes it excluded rather than silently passing over
them. "Nothing was deleted because everything is held" and "nothing was deleted because
nothing was old enough" are different facts.

## Privacy erasure

```bash
php artisan esign:privacy:erase-recipient 01J... --reason="Article 17 request 2026-88"
```

### What is erased

| Row | Column | Becomes |
|---|---|---|
| `envelope_recipients` | `name` | `Erased recipient` |
| `envelope_recipients` | `email` | `erased-<recipient ulid>@erased.invalid` |
| `envelope_recipients` | `identity_snapshot` | a marker recording that it was erased |
| `outbound_mails` | `to_email`, `to_name`, `subject` | the same tombstones |
| `outbound_mails` | `context.recipient_name`, `context.actor_name` | `Erased recipient` |
| `outbound_mails` | the address anywhere else in `context` | the tombstone address |
| `outbound_mail_events` | the address anywhere in `payload` | the tombstone address |
| `contracts` | the matching entry in `counterparties` (and the derived `counterparty_search`), on contracts with an instrument from this envelope | the same name and address tombstones |

The address uses the reserved `.invalid` TLD (RFC 2606), so it is unroutable by
construction, and it embeds the recipient's own ULID so two erasures on one envelope cannot
collide. A blank email would be indistinguishable from a bug.

**Every kind of message, not only the invitations.** The outbox records an invitation, a
reminder, and a one-time code against the recipient row, but a completion, cancellation,
expiry, decline, or admin-failure notice against the *envelope*. Matching on the recipient
alone therefore left the address in cleartext on every terminal notice the person received.
The match is the union of "this message was about this recipient" and "this message went to
this address, about this agreement", so it reaches every kind while leaving the messages to
the other parties on the same envelope exactly as they were. A different person who happens
to share the mailbox keeps every message about *their* agreements, because the address is
only ever matched inside the one envelope being erased.

The address is scrubbed out of the JSON on those rows too, not only out of the named
columns: a sender-authored `context.reason` and a provider's bounce body can both quote a
mailbox. `MailErrorRedactor` already strips addresses from provider payloads on the way in;
this is the belt to that brace. `outbound_mail_events` is append-only everywhere else, and
this is its one exception — the source, the event, the Message-ID, and the timestamps are
untouched, so the claim the row records survives and only the mailbox goes.

**Contract counterparties.** A contract copies its counterparties from the signers of the
envelope that created it ([`docs/contracts/README.md`](../contracts/README.md)), so the copy is
erased in the same transaction, through the `RecipientContactCopies` port the Contracts module
implements, and named in the audit event's `erased_columns`. Only the entry with the erased
address, and only on contracts with an instrument from this envelope, is rewritten.

The message rows themselves stay, with their states and timestamps. That a message was sent
is not personal data, and destroying the record of the contact is not what an erasure
request asks for.

### What is not erased, and why

**Signatures are not erased.** This is the part to be able to explain, because somebody will
eventually ask for it.

A signed agreement holds two things that look alike. One is contact data: the mailbox an
invitation went to, the display name on a reminder, the details captured to decide who was
let in. That has no evidential role once the agreement is executed, and it is what an
erasure request is about. The other is the instrument: the attestation chain, the digests it
binds, the field values drawn on the document, and the sealed executed PDF. Those are not
the service's record *about* a person; they are the agreement that person entered into.

Erasing an attestation would not remove personal data from an executed contract. It would
break the chain that proves the contract was agreed while leaving the contract itself in
force — worse for everybody, including the person asking.

Concretely, and each for its own reason:

- **`recipient_attestations`.** Immutable and chained: each row includes the digest of the
  previous acceptance, so altering any field invalidates every later link. They hold no
  contact details in the first place — an attestation binds recipient *ids*, digests, a
  consent version, a session reference, and hashed client evidence.
- **`envelope_field_values`, including the captured signature image.** Content of the
  agreement. `material_values_sha256` covers the shared ones and the executed PDF was
  rendered from all of them; changing one would leave every digest in `evidence.json`
  describing bytes that no longer exist.
- **The executed PDF, the completion report, and the evidence document.** Published,
  content-addressed, immutable. The name on the signature line is part of the instrument —
  **and so is the address beside it**: the completion report renders `Name <email>` for each
  party, and that page is also the last page of the executed PDF. Somebody answering a
  deletion request should say so plainly rather than discover it later.
- **`finalization_runs.input_snapshot`.** Holds each attestation's recipient name and address,
  and is covered by `finalization_runs.input_sha256`. Rewriting it would break the digest that
  makes a republish provably the same input.
- **`outbox_events.payload` and `outbox_events.canonical_body`.** Every `signing_request.*`
  event carries the party's name and address, and `canonical_body` is the exact byte string a
  webhook signature was computed over. The rows refuse deletion by design.

The last three were found by the September 2026 security review
([`docs/security/review-2026-09.md`](../security/review-2026-09.md), findings E-1, E-2, B-6),
which had to decide between a complete erasure and a verifiable record. The record wins: every
one of them sits inside something digested, and rewriting it would break a hash this product
asks a relying party to check. What changed is this list, which was incomplete in a way that
looked accidental.

The audit event records which columns were rewritten, how many message rows were touched,
the reason, and an explicit list of what was retained and why. It never records the values
that were erased — an erasure whose own trail quotes the address has erased nothing.

An erasure on a held envelope is refused. Running it twice is refused, so the trail cannot
imply two requests where there was one. **An erasure on a live envelope is refused too** —
`completed`, `cancelled`, `declined`, `expired`, and `finalization_failed` are the only states
it will act in. Erasing a recipient of an agreement that is still moving rewrites the address
its invitations and codes go to, so the signer becomes unreachable; and if the other parties
finish, the sealed executed PDF names that party as `Erased recipient` for good.

## Integrity verification

```bash
php artisan esign:artifacts:verify
```

Streams every published artifact back through the storage adapter, recomputes its SHA-256,
compares it to the row, and re-runs `ArtifactValidator` on the executed PDFs. Exit status is
non-zero the moment anything does not match. `routes/console.php` runs it weekly (Sunday
03:10) and each run is recorded in `artifact_verification_runs`. `esign:restore:verify` asks the
same verifier for published artifacts only, because its inventory re-reads imported contract
documents as a class of their own; that narrower run is reported but not recorded, so the
`artifact_integrity` probe never reads it as a verdict on documents it did not read.

The digest is always recomputed and never taken from an ETag: an ETag is a transfer checksum
whose algorithm depends on how the object was uploaded, which `docs/HANDOFF.md` section 12
forbids using as this application's document hash.

Which artifacts it reads is one rule, shared with the restore drill's inventory
(`App\Domain\Evidence\Retention\Inventory\PublishedArtifactRule`):

| Recorded state | Treatment |
|---|---|
| Artifact never published (`artifacts.published_at` null) | Exempt, counted as `unpublished` |
| `envelopes.purge_decided_at` set, whether the purge finished or was interrupted | Exempt, counted as `purge_decided` |
| The same, after somebody cleared `deleted_at` by hand | Still exempt: clearing the soft delete does not undo the decision |
| Anything else — live, soft-deleted inside or past the grace period, held on the envelope or its contract, kept again by a contract correction | Verified: bytes, recorded digest, and the seal on an executed PDF |

**Soft deletion is never an exemption.** `deleted_at` schedules the bytes for the purge; it
does not remove them, and until the purge records its decision the grace period, a hold or a
contract correction can still keep them. Neither elapsed time nor an object that happens to be
missing creates an exemption. A finding on a soft-deleted envelope says so in brackets — for
example `[envelope soft-deleted at … with no purge decided, so its artifacts must still exist;
envelope under legal hold]` — and the command prints what to do about it; see
[`backups.md`](backups.md#missing-artifacts-of-a-soft-deleted-envelope).

The summary line counts how many checked artifacts belong to soft-deleted envelopes and how
many were exempt, by reason. The exemption counts are printed only; the run row records what
was checked and found, and the readiness probe reads that.

**After upgrading from a release that skipped soft-deleted envelopes**, the first run can fail
on an envelope whose bytes a purge removed before purge decisions were recorded in
`purge_decided_at`: nothing in its row says the removal was intended. That is reported, not
inferred away. Confirm it against the `retention.artifact_blobs.purged` audit event for that
envelope and resolve it as a reviewed change, as described in
[`backups.md`](backups.md#missing-artifacts-of-a-soft-deleted-envelope).

It also re-reads every imported contract document (and recorded notice letter) whose bytes are
still kept, and checks it hashes to the SHA-256 on its record. Those are counted in the same
totals and fail the run the same way; a finding names the imported record and its contract
instead of an artifact and an envelope. A record whose bytes `esign:contracts:purge-imported`
removed is skipped, and so are all of them on a `--key-id` run, since none carries a seal. See
[`docs/contracts/README.md`](../contracts/README.md#integrity-of-imported-documents).

An in-process validator is a self-check, not an independent one — it shares a library with
the sealer. What it adds over the read-back check at publication time is elapsed time:
publication proved the bytes were durable that day, and this proves they still are.

The `artifact_integrity` readiness probe reads the last recorded run; see
[`health.md`](health.md).

## What is never automatic

- **Deleting an executed agreement.** Not until an operator sets a reviewed policy, and even
  then only through `esign:retention:run`, which never runs itself.
- **Removing the bytes of a soft-deleted envelope.** A second command, after a grace period.
- **Clearing a legal hold.** Only `esign:hold:release` or `esign:contracts:hold release`,
  with a reason.
- **Erasing a recipient.** One recipient at a time, by public id, with a reason.
- **Deleting `artifacts` rows, `document_revisions` rows through their model, or
  `esign_audit_events`.** All three refuse.
- **Restoring an agreement retention removed.** Deliberately manual; see the grace-period
  note above.

## Scheduling

`routes/console.php` schedules `esign:artifacts:verify` weekly and nothing else from this
module. The two retention commands are deliberately **not** scheduled by default: a
deployment that has not configured a policy has nothing for them to do, and a deployment
that has should decide for itself when destruction happens. To schedule them, add to
`routes/console.php`:

```php
Schedule::command('esign:retention:run', ['--force'])->dailyAt('02:30')->withoutOverlapping();
Schedule::command('esign:retention:purge-blobs', ['--force'])->dailyAt('03:30')->withoutOverlapping();
```

Run the purge after the sweep, not before. The grace period means the ordering cannot cause
a same-day destruction, but reading the pair in schedule order is how the next operator
understands them.

## Audit actions this module writes

| Action | Written by |
|---|---|
| `retention.legal_hold.placed` | `esign:hold:place` |
| `retention.legal_hold.released` | `esign:hold:release` |
| `contracts.legal_hold.placed` | `esign:contracts:hold place` |
| `contracts.legal_hold.released` | `esign:contracts:hold release` |
| `retention.auth_logs.deleted` | `esign:retention:run` |
| `retention.abandoned_drafts.deleted` | `esign:retention:run` |
| `retention.executed_envelope.deleted` | `esign:retention:run`, with every artifact digest |
| `retention.artifact_blobs.purge_decided` | `esign:retention:purge-blobs`, before the first delete, naming every object it committed to destroying |
| `retention.artifact_blobs.purged` | `esign:retention:purge-blobs`, with every purged digest |
| `retention.recipient.erased` | `esign:privacy:erase-recipient` |
| `contracts.imported_document.purged` | `esign:contracts:purge-imported --apply`, one per imported document |

All of them land in `esign_audit_events`, which is append-only through its model. A
deployment that wants that enforced rather than asserted grants the application's database
user INSERT and SELECT on that table and nothing else.

## Related

- [`docs/contracts/README.md`](../contracts/README.md) — contracts, instruments, and the backfill.
- [`backups.md`](backups.md) — what to back up, and the restore drill.
- [`health.md`](health.md) — the `artifact_integrity` probe.
- [`docs/evidence/finalization.md`](../evidence/finalization.md) — artifact publication and
  the staging pruner.
- [`docs/BLOB_STORAGE.md`](../BLOB_STORAGE.md) — why an object is garbage by set membership
  and never by age.

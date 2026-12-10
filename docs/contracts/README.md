# Contracts

An envelope ends at `completed`. A contract is what comes after: the agreement that envelope
executed, followed through the documents that later change it. This module records that
layer without changing how anything is signed.

Issues [#226](https://github.com/bherila/e-sign/issues/226) (the record),
[#227](https://github.com/bherila/e-sign/issues/227) (terms and derived status) and
[#228](https://github.com/bherila/e-sign/issues/228) (import) and
[#229](https://github.com/bherila/e-sign/issues/229) (amendments, renewals, terminations), part of
[#225](https://github.com/bherila/e-sign/issues/225). The code is `app/Domain/Contracts/`.

## The model

- **Contract** — the ongoing relationship, in one workspace. A title, its counterparties
  (names and addresses as plain text, copied from the signers of the original; they are not
  recipients and do not follow later corrections — a privacy erasure of a signer does reach
  them, see [`docs/operations/retention.md`](../operations/retention.md#what-is-erased)), an optional
  reference chosen by the workspace and unique within it, a status, flags, an optional
  contract-level legal hold, and `ended_at`.
- **Instrument** — one document in a contract's history, numbered by `sequence` from 1. Its
  `kind` is `original`, `amendment`, `renewal`, `termination`, `non_renewal_notice`, `notice`
  or `other`; `restates` marks an amendment that replaces all earlier terms. Its `source` is
  `envelope` (signed here; `envelope_id` names it, and one envelope belongs to at most one
  instrument), `imported` (executed elsewhere; `imported_record_id` names what was received,
  [below](#importing)) or `recorded` (a notice that was given but never signed;
  `imported_record_id` names the letter when there is one, [below](#recorded-notices)). The
  model refuses an envelope on anything but `envelope`, and an imported record missing from
  `imported`. It carries the executed and effective dates, an optional `note`, and who
  attached it (actor kind, id and label — the API shows the kind and label only).

**Status** is derived from the terms and the date, never set by a person: `pending`,
`active`, `expiring`, `expired` or `terminated` ([below](#how-status-is-derived)), or
`no_documents` for a contract that holds no document at all ([below](#moving-a-document)).
There is no endpoint, form or command that sets it. `superseded` is reserved for a contract
replaced by another and is not derived yet. The column is a string, so a later status needs no
migration; a client should treat a status it does not recognise as informational.

**Flags** are a JSON object keyed by flag, each with the reason and when it was raised. A messy
history is flagged rather than refused. Every change to the history or its terms raises and
clears them ([below](#history-flags)): `no_documents` once every document has been moved out,
`original_not_on_file` while no original is on file, and `history_needs_review` for an
ordering that cannot have happened.

**`ended_at`** is null while a contract is in force. The status refresh sets it when the
contract becomes `expired` (to the last term end) or `terminated` (to the termination's
effective date), at midnight UTC of that date, and clears it if a correction puts the
contract back in force. Retention counts from it ([below](#retention-and-legal-hold)).

## Terms

A contract's terms are what its documents say about when it runs. Six fields, each set **on an
instrument** — the document that says it:

| Field | Value | Meaning |
|---|---|---|
| `effective_date` | date | The first day the contract is in force. |
| `term_end` | date, or null | The **last** day of the current term, inclusive. Null is evergreen: no fixed end. |
| `auto_renew` | boolean | Whether the term renews by itself when it ends. |
| `renewal_term_months` | 1–120 | How long each renewal runs. Required with `auto_renew`. |
| `notice_period_days` | 0–3650 | How many days before a term end notice of non-renewal must be given. |
| `termination_effective_date` | date | The **first** day the contract is no longer in force. Only on a `termination` instrument. |

Dates are calendar dates (`YYYY-MM-DD`), not instants: a contract ends when a date is over, not
at an hour. Every field accepts null, which is a value ("no notice period") distinct from not
having been set on that instrument at all.

**Append-only.** Terms are stored in `contract_terms`, one row per field per save, with who set
it, when, and the reason given; rows are never updated or deleted (the model throws). A
correction is a later row for the same instrument and field, and the latest row wins. Rows
saved together share a `change_id`, so the history reads as changes, newest first, on the
detail page and in `term_history` from the API.

### The fold

The effective terms are the instruments' terms applied in `sequence` order, each field taking
the value of the last instrument that set it:

1. Start empty.
2. For each instrument, in `sequence` order: if it `restates`, **reset every field to unset**
   first; then apply the fields it carries.
3. `termination_effective_date` counts only on a `termination` instrument.

So an amendment that sets only `term_end` moves the end and keeps everything else; a restating
amendment replaces the lot, and a field it does not carry is unset afterwards. The detail page
and the API name the instrument each effective value came from. `TermsFold` is pure and
unit-tested (`tests/Unit/Contracts/TermsFoldTest.php`).

## How status is derived

`StatusCalculator` takes the effective terms, the effective dates of the contract's
`non_renewal_notice` instruments, today's date and the lead time, and returns the status and
the dates that explain it. It is pure; `tests/Unit/Contracts/StatusCalculatorTest.php` pins
every rule below.

0. **No documents** — the contract holds no instrument (every one was moved out):
   `no_documents`, and nothing else is derived. Terms belong to instruments, so it has none,
   and it has not ended. This is decided by `ContractStatusRefresher`, before the calculator,
   which only ever sees terms.

   **No terms** — nothing set, or everything null: `active`, and nothing else is derived. A
   contract signed here starts like this until someone records its terms, so it never
   expires by accident.
1. **Roll forward.** With `auto_renew`, a `renewal_term_months` and a `term_end`, a term that has
   passed renews: each renewal starts the day after the previous end and runs the renewal term,
   so the *k*-th end is `(term_end + 1 day) + k × months − 1 day`, always computed from the
   recorded end (31 January → 28 February → 31 March, never drifting to the 28th). It rolls until
   the current end is today or later, **unless a non-renewal notice blocks it**: a notice targets
   the first term end on or after its effective date, and that term does not renew.
2. **Ended.** The contract stops on the earlier of the day after a term end that will not renew,
   and a termination's effective date. From that day it is `expired` or `terminated`. A
   termination effective on the day the term would have lapsed counts as a termination.
3. **`pending`** before the effective date.
4. **`expiring`** within the lead time (default 30 days) of where it is heading: a term end that
   will not renew, or a future termination. A recorded termination that has not taken effect
   reads `active` or `expiring`, with `terminates_on` set. For a term that **will** renew, it
   reads `expiring` from the lead time before the **notice deadline** (`term end −
   notice_period_days`) through the deadline itself; once the deadline passes without notice the
   renewal is committed and it reads `active` again.
5. Otherwise **`active`**. An evergreen contract with no termination is active indefinitely.

Alongside the status the contract stores what it was worked out from, so the list can filter on
it: `effective_date`, `current_term_end` (after any renewals), `notice_deadline` (only for a term
that will renew, has a notice period, and has no termination recorded), `terminates_on`, and
`ends_on` — the day it will stop if nothing else is recorded, or null while it runs open-ended.

### A worked example

An original effective 2026-01-01, `term_end` 2026-12-31, `auto_renew` yes, renewal 12 months,
notice 60 days; lead time 30 days. Pinned day by day in `test_the_worked_example_in_the_readme`.

| Day | Status | Why |
|---|---|---|
| 2025-12-15 | `pending` | Before the effective date. |
| 2026-06-01 | `active` | The term ends 2026-12-31 and will renew; notice is due by 2026-11-01. |
| 2026-10-02 | `expiring` | 30 days before the notice deadline. `esign.contract.expiring` and `esign.contract.notice_deadline` go out. |
| 2026-11-02 | `active` | The deadline passed without notice: the renewal is committed. |
| 2027-01-01 | `active` | Renewed: the term now ends 2027-12-31. `esign.contract.renewed` goes out. |

Now a `non_renewal_notice` effective 2027-09-15 is recorded. It targets the term ending
2027-12-31, which will not renew: `ends_on` becomes 2027-12-31 and the notice deadline goes
away. It reads `expiring` from 2027-12-01 and `expired` from 2028-01-01
(`esign.contract.expired`), with `ended_at` 2027-12-31.

Had a termination effective 2027-06-30 been recorded instead, it would read `active` with
`terminates_on` 2027-06-30, `expiring` from 2027-05-31, and `terminated` from 2027-06-30.

### Timezone

"Today" is the calendar date in `esign.contracts.timezone` (`ESIGN_CONTRACTS_TIMEZONE`, default
`UTC`): one zone for the whole deployment, never the viewer's or a counterparty's. A contract
whose term ends on 31 December is `expired` from the first refresh on 1 January in that zone.
The lead time is `esign.contracts.expiring_lead_days` (`ESIGN_CONTRACTS_EXPIRING_LEAD_DAYS`,
default 30). The date a non-renewal notice took effect is its instrument's `effective_at` (a
UTC date), or else its `executed_at` read in the contracts zone.

## Setting terms

Terms are set on one instrument at a time, with a reason:

- **Web:** *Edit terms* on each document on the contract's page. Owners, admins and senders
  (`manageContracts`); the auditor sees the terms and their history but no form.
- **API:** `POST /api/v1/contracts/{contract}/instruments/{instrument}/terms`, scope
  `contracts:write`, body `{"terms": {...}, "note": "..."}`. Only the fields sent change. See
  [`docs/api/native-v1.md`](../api/native-v1.md#recording-contract-terms).

Both call `TermsRecorder`, which is also the seam import, the amendment flows and
[terms from signed field values](#terms-from-signed-field-values) use. In one
transaction, under the contract's row lock, it:

1. validates each value (`TermField::normalise`), and refuses `termination_effective_date`
   on anything but a termination;
2. drops a value equal to what the instrument already carries, so saving the same form twice
   records nothing;
3. folds the terms **as they would be** and refuses an incoherent result: a term end or
   termination before the effective date, or auto-renew without a renewal term or a term end;
4. appends the rows, writes a `contracts.terms_set` audit event with every change and the
   reason; and
5. **refreshes the status immediately**, through the same `ContractStatusRefresher` the daily
   job uses, so the response already shows the new status — and any webhook the new state calls
   for is published in the same transaction.

A refusal is `422 validation_failed` keyed by `terms.<field>`.

## The daily refresh

```bash
php artisan esign:contracts:refresh-status             # every contract, as of today
php artisan esign:contracts:refresh-status --chunk=200 # smaller batches
```

Time alone moves a contract — a term end passes, a deadline comes inside the lead time, a
renewal rolls over — so the refresh runs **daily at 00:05 in the contracts timezone**
(`contracts:refresh-status` in `routes/console.php`, without overlapping). For each contract, in
id order and in chunks, it locks the row, recomputes, writes the status, the derived dates and
`ended_at`, audits a change of status or end (`contracts.status_changed`), and publishes the due
webhooks. It is idempotent: a second run the same day writes and publishes nothing. A missed day
is caught up on the next run. One contract failing is logged and counted; the rest continue and
the command exits non-zero.

## Webhooks

Contract events go through the same outbox, endpoints, signing and retries as envelope events
([`docs/delivery/webhooks.md`](../delivery/webhooks.md)). Names we invent carry the `esign.`
prefix, so these are:

| Event | When | Once per |
|---|---|---|
| `esign.contract.expiring` | the status becomes `expiring` | term end, or termination date |
| `esign.contract.notice_deadline` | a renewing term's notice deadline comes inside the lead time | term end |
| `esign.contract.renewed` | an auto-renewing term rolled over | new term end |
| `esign.contract.expired` | the status becomes `expired` | term end |
| `esign.contract.terminated` | the status becomes `terminated` | termination date |

**Exactly once.** Each event is recorded in `contract_notifications` under a unique
`(contract, event, period)` key, where the period names the term end or termination it is
about (`term_end:2026-12-31`, `termination:2027-06-30`). The row commits with the outbox event
and the status; two refreshes racing on one contract are serialized by its row lock, and the
unique index stops anything else. A correction that moves a date is a new period, with its own
events. Events are worked out from where the contract stands, not from a diff, so a contract
whose terms are first recorded long after it renewed several times gets one `renewed`, for the
current term.

Every event carries the contract as the refresh left it and the day it was computed for:

```json
{
  "contract": {
    "id": "01J...",
    "reference": "SYN-001",
    "title": "Synthetic supply agreement",
    "status": "expiring",
    "effective_date": "2026-01-01",
    "current_term_end": "2026-12-31",
    "will_renew": true,
    "notice_deadline": "2026-11-01",
    "terminates_on": null,
    "ends_on": null,
    "ended_on": null,
    "terms": {
      "effective_date": "2026-01-01",
      "term_end": "2026-12-31",
      "auto_renew": true,
      "renewal_term_months": 12,
      "notice_period_days": 60,
      "termination_effective_date": null
    }
  },
  "as_of": "2026-10-02",
  "reason": "notice_deadline"
}
```

`expiring` adds `reason` (`term_end`, `termination` or `notice_deadline`); `renewed` adds
`previous_term_end`. There are no counterparties in the payload: a receiver that needs them
reads `GET /api/v1/contracts/{id}`.

## How a completed envelope becomes a contract

Every completed envelope becomes a contract with one `original` instrument. Signing does not
know this happens:

1. The Contracts service provider appends `ContractRecordingTrigger` to Signing's
   `EnvelopeEventSink` composite, the same way Evidence adds the finalization trigger.
2. On `completed` the trigger writes nothing. It schedules a queued job,
   `RecordEnvelopeContract`, for **after** the completion transaction commits, so a contract
   can never exist for a completion that rolled back, and a failure here can never roll a
   completion back. A failure to even queue the job is logged and swallowed.
3. The job calls `ContractRecorder`, which is idempotent: an envelope that already has an
   instrument is returned as it is, and a race between two workers ends at the unique
   `envelope_id` index, not in a duplicate.

Each contract created writes `contracts.contract_created` and each instrument
`contracts.instrument_attached` to the audit trail, with the actor that caused it.

An envelope [sent against a contract](#sending-against-a-contract) is the exception: the
recorder attaches it to that contract instead of starting one.

The safety net is the backfill.

## Terms from signed field values

A template can say which of its fields carry contract terms. Each field takes at most one **term
role**, and each role is held by at most one field of a version:

| Role | Field type | Read as |
|---|---|---|
| `effective_date` | `agreement_date` | The `YYYY-MM-DD` the party entered. |
| `term_end` | `agreement_date` | The same. |
| `termination_effective_date` | `agreement_date` | The same. Recorded only on a `termination` instrument. |
| `auto_renew` | `checkbox` | Ticked or not, as submitted. |
| `renewal_term_months` | `text` | A whole number, optionally followed by `month`/`months`: `12`, `12 months`. |
| `notice_period_days` | `text` | A whole number, optionally followed by `day`/`days`: `30`, `30 days`. |

`signing_date` and `approval_date` fields cannot carry a role: the service fills them from its
own clock and never stores them as values. The schema has no number type, so the two counts are
read from a text field. The role names are the term field names, so a role maps onto the term of
the same name.

**Where it is kept.** The roles are not part of the field schema document — that document is
digest-bound, versioned and mirrored by the editor's own validator. A template version stores
them beside it, as `term_roles` (field id to role); publishing freezes them with the rest of the
version. An envelope created from the version copies them into its own `field_term_roles`,
which never changes after, so editing the template later changes nothing about agreements already
sent. Preparation owns the vocabulary (`TermRole`); Signing only carries the copy; neither knows
contracts exist. See [`docs/preparation/templates.md`](../preparation/templates.md#contract-term-roles)
for setting them and the errors.

**When they are read.** In the recorder's transaction, right after the envelope's instrument is
attached — as an original, to the contract it was [sent against](#sending-against-a-contract), or
to a contract of its own when the link fell back — the values are recorded on the new instrument
through `TermsRecorder::set()`, as one change, with the note *From signed field values.* and the
recorder's actor. Each row keeps `source = field_value` and the field it came from
(`source_field_id`). Status and history flags are then refreshed once, after these and any date
the sender gave are all recorded, so no status reached only in between is stored or sent as a
webhook. Because
they belong to the new instrument, a later instrument's values override earlier ones field by
field, exactly like terms set by hand.

**Never blocking.** A value that cannot be recorded never keeps the document out. It is skipped,
the rest are recorded, and one `contracts.envelope_terms_not_applied` event lists each skipped
term with its field and reason:

| Reason | When |
|---|---|
| `no_value` | The field holds nothing: an optional field left empty, or a checkbox nobody submitted. |
| `unreadable` | The value does not read as the term, e.g. `about a year` for a renewal term. |
| `field_absent` | The envelope's field set has no such field of a type that can carry the role. |
| `explicit_input` | The sender stated an effective date when sending against the contract (below). |
| `refused` | `TermsRecorder` refused it, e.g. a term end before the effective date, or a termination date on anything but a termination. |

When `TermsRecorder` refuses the set, only the values at fault are dropped and the rest retried,
so one bad value does not lose the others. A refusal can name a term the fields did not carry — an
effective date later than an end an earlier document recorded is reported against the end — and
then the value of the fields' own that conflicts with it (the effective date) is the one dropped.

**Explicit input wins.** The only term a sender can state when sending is the effective date on
the link to a contract. When they did, a field with the `effective_date` or
`termination_effective_date` role is skipped as `explicit_input`, and the sender's date is what
is recorded (as the instrument's effective date and, on a termination, its
`termination_effective_date`). A termination sent without a date takes its date from the field.
Terms recorded by hand afterwards are later rows and win as always.

**The backfill** records through the same recorder, so an envelope that carries roles gets its
terms when the backfill attaches it. Envelopes created before roles existed carry none, and for
them nothing changes.

## The backfill

```bash
php artisan esign:contracts:backfill --dry-run   # how many completed envelopes have no contract
php artisan esign:contracts:backfill             # record them
php artisan esign:contracts:backfill --chunk=200 # smaller batches
```

It walks completed envelopes with no instrument, in id order and in chunks, and records each
one through the same `ContractRecorder`. Running it twice records nothing the second time. A
failure on one envelope is logged and counted, the rest continue, and the command exits
non-zero. Soft-deleted envelopes (already removed by retention) are skipped.

It is also **scheduled hourly** in `routes/console.php` (`contracts:backfill`), so a
completion whose job was lost — a queue outage, a failed dispatch — is picked up within the
hour without anyone noticing.

### Deploying

After deploying the release that adds this module:

1. Run the migration as usual.
2. Run `php artisan esign:contracts:backfill --dry-run` and then
   `php artisan esign:contracts:backfill`. The scheduler would get there within the hour,
   but running it by hand means the count is in front of you.
3. **Do this before the next `esign:retention:run`.** Until the backfill has run, an
   envelope completed before the upgrade belongs to no contract and is judged by its own
   completion date, which is the old rule. See
   [`docs/operations/retention.md`](../operations/retention.md#agreements-that-belong-to-a-contract).

## Importing

Agreements executed somewhere else — before this application, or by another system — come in as
imported instruments. An import never enters preparation: the PDF is not preflighted, flattened,
sealed or stamped, and no envelope exists for it.

### What is kept

- **The PDF, byte for byte**, with our own SHA-256, through the same `ArtifactStore` port as
  every artifact but under its own root and kind: `imported/{workspace}/imported_pdf-{sha256}.pdf`.
  It is not a row in `artifacts`, which belongs to envelopes; envelope housekeeping
  (`esign:artifacts:prune-staging`, `esign:retention:purge-blobs`) never walks that root.
  The same PDF imported again in the workspace reuses the object once it hashes to its key; it
  is never written over, since it may already back other agreements. A new object is written
  and read back under `imported/{workspace}/staging/`, then moved into place, so its key never
  holds a partial write. An object that no longer hashes to its key is logged and left alone,
  and the import is refused (`409`, `details.reason: "stored_document_mismatch"`).
- **An imported record** (`contract_imported_records`): the digest and size, the source system
  and the id there, the source's own digest and algorithm if it gave one, the **verification
  state** — `matched`, `mismatched` (imported anyway, and said so) or `unverifiable` (no digest
  given) — the importer and the time, and an optional note. Embedded signatures are reported as
  `not_validated`: nothing inside the PDF is checked. The record is immutable; the one later
  write is retention marking its bytes gone.
- **The label "Imported — not executed here"** on every surface that shows it: the API
  (`source_label`, `imported_record.label`), the contract page, and an `X-Esign-Source` header on
  the download.

### One document

`POST /api/v1/contracts/import` (`contracts:write`), or *Import a signed document* on the
contracts pages (owner, admin, sender; the auditor reads what was imported and nothing more).

- An **original** starts a contract with its title, counterparties and optional reference
  (unique in the workspace) — unless it names, by id or reference, a contract that has no
  original yet, which it then joins. An original for a contract that already has one is
  refused (`409 conflict`, `contract_has_original`).
- **Any other kind** names its contract by `contract_id` or `contract_reference`. A reference
  not yet in use starts a contract, flagged `original_not_on_file`, when the line gives a title.
- **Dates.** `executed_date` is required and places the instrument in the history: an
  instrument executed before ones already there is inserted and the later ones renumbered, so
  importing an original after its amendments still puts it first. `effective_date` is the
  instrument's own; the `effective_date` *term* is separate and only set when `terms` says so.
  Imported dates are calendar days, stored at midnight UTC and read as such.
- **Terms** the document sets may be sent with it; they go through `TermsRecorder::set()`
  exactly as the terms endpoint would, so an incoherent set refuses the whole import.
- **Idempotent on (workspace, source system, source id),** compared exactly on every database:
  `Doc-1` and `doc-1` are two documents. The same details again answer
  `already_imported` and write nothing; the note is commentary and is not compared. Different
  details — another document, date, kind or contract — are refused with `409 import_conflict`
  naming what differs, and the first import stands. To correct an import, import again under a
  new source id.
- Every import is audited: `contracts.document_imported`, `contracts.instrument_attached`, and
  `contracts.contract_created` when it started one.

From the page, the source fields may be left empty: the source is then `web-upload` and the id
the document's own SHA-256, so uploading the same file twice is a repeat rather than a copy.

A combined scan — one PDF holding an original and its amendments — is imported as one
instrument of the earliest kind, with a note saying what it contains.

### Upload-first and manifests

Every route in — inline, the page's upload, and the upload-first PUT that manifests use — takes
only a file that starts with `%PDF-` and whose content sniffs as a type on
`esign.documents.allowed_mimetypes`; the page's form also applies that allowlist in its Form
Request.

A PDF over 4.5 MB, and every document in a manifest, is uploaded first:
`POST /api/v1/contracts/import/uploads` returns a `document_id` and a signed URL; the bytes are
PUT there (streamed through the application, at most 50 MB, nothing presigned), and the
`document_id` is then usable by one import for 24 hours.

An upload that was never used is removed, with its file, once it has been expired for
`esign.contracts.unused_upload_grace_days` (`ESIGN_CONTRACTS_UNUSED_UPLOAD_GRACE_DAYS`, default
7):

```bash
php artisan esign:contracts:prune-uploads --dry-run   # how many would go
php artisan esign:contracts:prune-uploads             # remove them
```

It runs **daily at 04:40** (`contracts:prune-uploads` in `routes/console.php`, without
overlapping) and logs and prints what it removed. A used upload is never touched: its bytes are
the imported record's. Because the file sits under the same content-addressed key as an imported
document of the same bytes, the file is deleted only when no imported record whose bytes are
still kept, and no upload still waiting to be imported, names it; the row goes either way. Each
upload is decided under its own row lock and deleted with a `WHERE` that repeats the test, so an
import claiming it at that moment either wins (and the upload stays) or finds it gone; an import
can no longer claim it anyway once it has expired. A new PUT of the same bytes can reuse the
file just as it is being deleted, before its own row names it; once the row does, the PUT checks
the file is still there and stores it again if it went, so a PUT that succeeded always has its
bytes (if that fails, the PUT fails and the same URL can be retried). A file that cannot be
deleted leaves its row for the next run. It is idempotent, and in a restore drill (`ESIGN_RESTORE_DRILL`) it does nothing.

`POST /api/v1/contracts/import/manifests` imports up to 200 such documents at once, as JSON or
CSV. Lines that share a reference become one contract, imported in executed-date and then
effective-date order; each line reports its own outcome — `created`, `attached`,
`already_imported`, or an error with the same body the single import would answer — and one
failing does not stop the others. Re-running a manifest changes nothing. The run is synchronous
and audited as `contracts.manifest_imported` when it changed anything.

### History flags

Recomputed from the whole history on every import, raised rather than refused, and audited as
`contracts.flags_changed`:

| Flag | Raised while |
|---|---|
| `no_documents` | Every document the contract held was moved to another contract. The contract and its history are kept; attaching or moving anything back clears it. |
| `original_not_on_file` | No original is on file. Cleared when one is imported into the contract. |
| `history_needs_review` | The history cannot be right as recorded: more than one original; a later document taking effect before the original did; an amendment, renewal or non-renewal notice taking effect on or after a termination took effect. The reason names the instruments and dates. |

`HistoryFlags::apply()` is the one computation, and every writer calls it under the contract's
lock: import, the recorder (an original or an envelope sent against a contract), a recorded
notice, a move (for both contracts) and `TermsRecorder` — so setting a termination date that
falls before a later amendment raises `history_needs_review` at once, and correcting it clears
it.

### Retention of imported documents

An imported document follows its contract exactly as an envelope does: kept while the contract
has not ended, kept under the contract's legal hold, and otherwise removed once the contract's
`ended_at` is older than the executed-documents window plus the purge grace period (an
imported record has no soft-delete stage, so the grace is added up front). Evidence's sweep
selects envelopes and never sees one, so this module applies the rule itself:

```bash
php artisan esign:contracts:purge-imported          # report
php artisan esign:contracts:purge-imported --apply  # remove
```

With no `esign.retention.executed_documents_days` nothing is ever removed. Eligibility is
checked again at the moment of removal, holding the locks of every contract whose records name
the same object. Because storage is content-addressed, one PDF can back several records: each
record is marked purged when its own check passes, but the object is deleted only by the last
reference — while any other record still holds it, it stays. The last record is not marked at
all while an upload that can still be imported names the same bytes: it stays eligible, so a
later run marks it once that upload has become a record of its own, or removes the object once
the upload has expired unused (an upload is usable for 24 hours). An import checks that the object is still there, with its digest, before
recording it. A purged record keeps its digest, source and importer, is still shown, and reads
as removed (its download is a 404 saying so) even while its bytes remain for another record.
Each purge is audited as `contracts.imported_document.purged`.

### Integrity of imported documents

`esign:artifacts:verify` (weekly, [`docs/operations/retention.md`](../operations/retention.md#integrity-verification))
re-reads every imported document and every recorded notice's letter whose bytes are still kept,
recomputes its SHA-256 and compares it with the record's, alongside the envelope artifacts. A
missing or unreadable object, or one that no longer hashes to the record's digest, is counted
with the artifacts' problems, fails the run (and so the `artifact_integrity` probe), and is
named in the findings by the imported record and its contract — never the storage key. There is
no seal to validate: nothing here sealed it. A record whose bytes retention removed is not
checked, and a run narrowed to one seal key (`--key-id`) skips imported documents; `--workspace`
and `--since` (against when it was imported) narrow them as they do artifacts. Evidence reads
them through its `VerifiableDocuments` port, which this module implements
(`Retention/ImportedDocumentsForVerification`); the restore drill re-reads them as their own
object class instead.

## Changing a contract

Issue [#229](https://github.com/bherila/e-sign/issues/229). Three ways a contract's history
grows or changes after it starts, besides importing: an agreement signed here against it, a
notice recorded without a signature, and a document moved from one contract to another. Each
places the instrument **in date order** — after every instrument executed earlier, or on the
same day and effective no later — renumbering the ones after it one row at a time
(`History/InstrumentPlacement`), then works out the flags and the status again. Every one is a
write: owners, admins and senders (`manageContracts`, `contracts:write`).

### Sending against a contract

An envelope can be sent as an `amendment` (optionally `restates`), `renewal`, `termination`,
`non_renewal_notice`, `notice` or `other` instrument of an existing contract, with an optional
effective date. Never `original`: an envelope sent against nothing already starts a contract
of its own.

- **Where it is said.** `contract` on `POST /api/v1/envelopes` and `PATCH
  /api/v1/envelopes/{id}` (`{"id"|"reference", "kind", "restates", "effective_date"}`; `null`
  on the patch clears it), and *Send an agreement against this contract* on the contract page,
  which opens the new-agreement page with the contract chosen. It needs `contracts:write` on
  top of `envelopes:write` (`403 insufficient_scope` otherwise), and `manageContracts` on the
  web. A contract outside the envelope's workspace is `422` on `contract.id` or
  `contract.reference`.
- **Where it is kept.** `contract_envelope_links`, owned by this module and keyed by envelope.
  Signing and Preparation never read it, so an envelope carries no trace of contracts, and the
  Firma-compatible facade is unchanged. The link can be set, changed or cleared only while the
  envelope is a draft (`409 envelope_not_draft` after), and every change is audited
  (`contracts.envelope_linked`, `contracts.envelope_unlinked`). Retention's hard-delete of an
  abandoned draft takes the link with it (the foreign key cascades).
- **On completion.** The recorder reads the link inside its transaction and, holding the
  contract's lock, attaches the envelope there as that kind, executed when it completed and
  effective on the date given. The envelope's API resource shows `contract.instrument_id`
  from then on. It stays idempotent: an envelope already attached is returned as it is.
- **A termination with an effective date** also records `termination_effective_date` on the
  new instrument through `TermsRecorder`, so `terminates_on` and the status follow at once. If
  the contract's terms make that date impossible by then (before the contract took effect),
  the document is still attached, the term is not, and `contracts.envelope_terms_not_applied`
  says so in the history; record the date by hand.
- **Terms from its fields.** An envelope sent from a template with term roles records them on
  the new instrument, overriding the contract's earlier terms field by field; an effective date
  given when sending wins over the fields. See
  [Terms from signed field values](#terms-from-signed-field-values).
- **Legal hold** does not keep a signed document out: holding a contract preserves it, and the
  new instrument is preserved with it.
- **If the contract is gone.** Contracts are never deleted and never change workspace, but the
  recorder does not assume it: if the linked contract is not in the envelope's workspace when
  it completes, the envelope starts a contract of its own as the kind it was sent as, with a
  note on the instrument saying why, `contracts.envelope_link_fell_back` in the history, and
  `original_not_on_file` raised. Move it if it belongs elsewhere.

### Recorded notices

A termination, non-renewal notice or other notice that was given — by letter, by email — but
never signed here: `POST /api/v1/contracts/{contract}/notices`, or *Record a notice* on the
contract page.

- `kind` (`termination`, `non_renewal_notice` or `notice`), `effective_date`, `reason`, an
  optional `given_date` (defaults to today in the contracts timezone; it places the notice in
  the history) and an optional PDF of the letter.
- The instrument's `source` is `recorded`, labelled **"Recorded — not signed"** everywhere,
  never "Signed here". The reason is its `note`.
- The letter is stored like an imported document (an `ImportedRecord` with source system
  `#recorded-notice`, which no import can use) — byte for byte, readable through the same
  download, and kept, held and purged by the same rules as imported documents.
- A **termination**'s effective date is recorded as its `termination_effective_date` term, so
  `terminates_on` and the status follow at once, and an impossible date is refused (`422`,
  nothing written). A **non-renewal notice** needs no term: the fold already stops an
  auto-renewing contract at the end of the term the notice falls in. A **notice** changes no
  term.
- A legal hold does not prevent recording one.

### Moving a document

A document filed under the wrong contract is moved, not deleted and re-imported:
`POST /api/v1/contracts/{contract}/instruments/{instrument}/move` with `to_contract_id` or
`to_contract_reference` and a `reason`, or *Move* beside each document on the contract page.

- Only within the workspace; a contract in another workspace does not exist here.
- **Refused while either contract is under legal hold** (`409 legal_hold`, naming it): a hold
  keeps documents where they are. Moving to the contract it is already in is `409
  same_contract`; `409 instrument_moved` when someone else moved it out of that contract first.
- The instrument takes its terms with it. A term entry belongs to the instrument that set it,
  so both contracts' effective terms, `term_history`, status and flags are worked out again
  from what each holds now; the entry still records the contract it was set in.
- Both histories are renumbered from 1 — the target makes room in date order, the source
  closes the gap — one row at a time, because MySQL and MariaDB check the unique
  `(contract_id, sequence)` index row by row.
- Each move is a row in `contract_instrument_moves`, which is append-only (the model throws on
  update and delete): who, when, why, and the sequence before and after. A move back is
  another move. It is audited on both sides (`contracts.instrument_moved_out`,
  `contracts.instrument_moved_in`).
- A contract left with no documents is kept, with its history, flagged `no_documents`, and its
  status is `no_documents` too: nothing is on file, so nothing is in force, and no date is
  derived (`ended_at` is null, so it is not counted as ended either). Attaching a document —
  signed here, imported, a recorded notice — or moving one back derives the status from the terms
  again. Both transitions are status changes, audited as `contracts.status_changed` and shown in
  the history; no webhook is sent for them. The status is listed and filtered like the others
  (`?status=no_documents`, a chip on the contracts page, `list_contracts` over MCP).
- **Deploying it.** No migration: the column is a string. A contract emptied by a release
  before this one is stored as `active`; the daily status refresh gives it `no_documents` on its
  first run, and a move into or out of it does at once. **Rolling back** past this release needs
  one step first, because earlier releases read the status as a closed set and fail on a value
  they do not know: put those contracts back on the status those releases derive for them
  (`UPDATE contracts SET status = 'active' WHERE status = 'no_documents'`).

## History

`GET /api/v1/contracts/{contract}/history` (`contracts:read`), and the *History* section of the
contract page for every role: every change, oldest first, paged by cursor like every list.

It is read from the audit trail, not kept a second time: contract created; each document
signed here, imported or recorded; agreements prepared against the contract and withdrawn;
terms set, by hand or from signed field values; terms that could not be applied; status changed; flags raised and
cleared; documents moved out and in; legal hold placed and released. Each entry has a `type`,
`at`, the actor's kind and label, a one-line `summary` and the machine-readable `details`.

A document's arrival belongs to the contract it first arrived in. When it is moved, the source
keeps its arrival and shows the move out; the target shows the move in. The query takes two
small reads (the instruments here and the moves touching them) and then one query over the
audit events, keyset-paged on the event id, and each entry is presented from its own payload —
the number of queries does not grow with the page.

## Retention and legal hold

- A contract that has not ended keeps the envelope of every instrument, however old. **That
  includes every contract with no terms recorded, and every evergreen contract: their envelopes
  are kept indefinitely**, whatever the executed-documents window says. Record a term end or a
  termination to let the window start.
- Once a contract has ended, the executed-documents window counts from `ended_at`: an
  envelope is a candidate only when its own completion and its contract's end are both older
  than the window.
- A legal hold on the contract protects every instrument's envelope — in the sweep, the blob
  purge, and a privacy erasure.
- `ended_at` follows the status: set when a contract expires or is terminated, cleared again if a
  correction puts it back in force — at which point its envelopes are protected again.
- An envelope that belongs to no contract is retained exactly as before.
- Imported documents, and the letters attached to recorded notices, follow the same window,
  end and hold through their own command ([above](#retention-of-imported-documents)).
- A legal hold also keeps every document where it is: moving one into or out of a held
  contract is refused ([above](#moving-a-document)). Attaching a newly signed document or
  recording a notice is not.

```bash
php artisan esign:contracts:hold place   <contract> --reason="Preservation notice 2026-14"
php artisan esign:contracts:hold release <contract> --reason="Matter closed"
```

Both require a reason, placing twice is refused (so the first placement date survives), and
both write an audit event (`contracts.legal_hold.placed`, `contracts.legal_hold.released`).
An envelope held through its contract cannot be released with `esign:hold:release`; the
refusal names the contract.

Placing and releasing take the contract's row lock, which every retention path that destroys an
instrument's bytes also holds while it decides, so a hold is never overtaken by a destruction
that had not yet started. A hold that arrives after one had started — an envelope the blob purge
has already committed to destroying, an imported document whose bytes are gone — is still
placed, for the rest, and names each instrument it cannot preserve, in the command's output and
in the audit event's `not_preserved`
([`docs/operations/retention.md`](../operations/retention.md#how-retention-and-preservation-are-serialized)).

Evidence never reads a contracts table. It asks through
`App\Domain\Evidence\Contracts\RetentionAnchors`, which this module implements
(`Retention/ContractRetentionAnchors`). The port has no default binding, so a deployment
without the Contracts provider fails loudly instead of sweeping as though no contract
existed.

## Where to see them

- **Web:** *Contracts* in the workspace navigation, for every role (the auditor included):
  `/workspaces/{workspace}/contracts` lists them, newest first, with status chips, an *Expiring
  soon* chip, and counterparty and reference search; each row shows the next date that matters.
  The detail page shows the status, the effective terms and which document set each (and, for a
  term read from the agreement's fields, *from signed field values*), what happens next (the
  term end, notice deadline or termination), the counterparties, each document with a link to
  the agreement that executed it — or, for an imported one, its label, verification state and a
  download of the PDF as received; for a recorded notice, its label, reason and letter — the
  term history (naming the field a value came from), and the contract's history. Someone who
  may write contracts also sees *Send an agreement against this contract*, *Record a notice*,
  and *Move* beside each document.
- **API:** `GET /api/v1/contracts` (with `?expiring_before=YYYY-MM-DD`),
  `GET /api/v1/contracts/{contract}`, `GET /api/v1/contracts/{contract}/history` and
  `GET /api/v1/contracts/{contract}/instruments/{instrument}/document`, scope `contracts:read`;
  recording terms, importing, recording a notice and moving a document need `contracts:write`,
  and so does sending an envelope against a contract. See [`docs/api/native-v1.md`](../api/native-v1.md#listing-contracts).

`expiring_before=D` lists contracts not yet ended whose `ends_on` is on or before D, or whose
notice deadline falls between today and D: everything that needs a decision by then.

Writing a contract is for owners, admins and senders (`manageContracts` on the web,
`contracts:write` on the API); the auditor stays read-only. Recording terms, importing,
sending against a contract, recording a notice and moving a document are such writes.

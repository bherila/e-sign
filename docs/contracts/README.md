# Contracts

An envelope ends at `completed`. A contract is what comes after: the agreement that envelope
executed, followed through the documents that later change it. This module records that
layer without changing how anything is signed.

Issues [#226](https://github.com/bherila/e-sign/issues/226) (the record),
[#227](https://github.com/bherila/e-sign/issues/227) (terms and derived status) and
[#228](https://github.com/bherila/e-sign/issues/228) (import), part of
[#225](https://github.com/bherila/e-sign/issues/225). The code is `app/Domain/Contracts/`.

## The model

- **Contract** — the ongoing relationship, in one workspace. A title, its counterparties
  (names and addresses as plain text, copied from the signers of the original; they are not
  recipients and do not follow later corrections — a privacy erasure of a signer does reach
  them, see [`docs/operations/retention.md`](../operations/retention.md#what-is-erased)), an optional
  reference chosen by the workspace and unique within it, a status, flags, an optional
  contract-level legal hold, and `ended_at`.
- **Instrument** — one executed document in a contract's history, numbered by `sequence`
  from 1. Its `kind` is `original`, `amendment`, `renewal`, `termination`,
  `non_renewal_notice`, `notice` or `other`; `restates` marks an amendment that replaces all
  earlier terms. Its `source` is `envelope` (signed here; `envelope_id` names it, and one
  envelope belongs to at most one instrument) or `imported` (executed elsewhere;
  `imported_record_id` names what was received, [below](#importing)). Exactly one of the two
  references is set, and it is the one `source` names; the model refuses to save anything else.
  It carries the executed and effective dates and who attached it (actor kind, id and label —
  the API shows the kind and label only).

**Status** is derived from the terms and the date, never set by a person: `pending`,
`active`, `expiring`, `expired` or `terminated` ([below](#how-status-is-derived)). There is no
endpoint, form or command that sets it. `superseded` is reserved for a contract replaced by
another and is not derived yet. The column is a string, so a later status needs no migration;
a client should treat a status it does not recognise as informational.

**Flags** are a JSON object keyed by flag, each with the reason and when it was raised. A messy
history is flagged rather than refused. Import raises and clears them
([below](#history-flags)): `original_not_on_file` while no original is on file, and
`history_needs_review` for an ordering that cannot have happened.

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

0. **No terms** — nothing set, or everything null: `active`, and nothing else is derived. A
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

Both call `TermsRecorder`, which is also the seam import and the amendment flows will use. In one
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

The safety net is the backfill.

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
| `original_not_on_file` | No original is on file. Cleared when one is imported into the contract. |
| `history_needs_review` | The history cannot be right as recorded: more than one original; a later document taking effect before the original did; an amendment, renewal or non-renewal notice taking effect on or after a termination took effect. The reason names the instruments and dates. |

Recording terms through the terms endpoint does not re-evaluate them yet.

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
- Imported documents follow the same window, end and hold through their own command
  ([above](#retention-of-imported-documents)).

```bash
php artisan esign:contracts:hold place   <contract> --reason="Preservation notice 2026-14"
php artisan esign:contracts:hold release <contract> --reason="Matter closed"
```

Both require a reason, placing twice is refused (so the first placement date survives), and
both write an audit event (`contracts.legal_hold.placed`, `contracts.legal_hold.released`).
An envelope held through its contract cannot be released with `esign:hold:release`; the
refusal names the contract.

Evidence never reads a contracts table. It asks through
`App\Domain\Evidence\Contracts\RetentionAnchors`, which this module implements
(`Retention/ContractRetentionAnchors`). The port has no default binding, so a deployment
without the Contracts provider fails loudly instead of sweeping as though no contract
existed.

## Where to see them

- **Web:** *Contracts* in the workspace navigation, for every role (the auditor included):
  `/workspaces/{workspace}/contracts` lists them, newest first, with status chips, an
  *Expiring soon* chip, and counterparty and reference search; each row shows the next date
  that matters. The detail page shows the status, the effective terms and which document set
  each, what happens next (the term end, notice deadline or termination), the counterparties,
  each document with a link to the agreement that executed it — or, for an imported one, its
  label, verification state and a download of the PDF as received — and the term history.
- **API:** `GET /api/v1/contracts` (with `?expiring_before=YYYY-MM-DD`),
  `GET /api/v1/contracts/{contract}` and
  `GET /api/v1/contracts/{contract}/instruments/{instrument}/document`, scope `contracts:read`;
  recording terms and importing need `contracts:write`. See [`docs/api/native-v1.md`](../api/native-v1.md#listing-contracts).

`expiring_before=D` lists contracts not yet ended whose `ends_on` is on or before D, or whose
notice deadline falls between today and D: everything that needs a decision by then.

## What comes next

The record, terms and import are three of five pieces. The seams the rest build on:

| Piece | Builds on |
|---|---|
| Amendments, renewals, terminations | `InstrumentKind` already has every kind, and `sequence` orders the history. An envelope sent against a contract attaches on completion instead of creating a new one — the recorder is the one place that decides. The fold already honours `restates`, `termination_effective_date` on a termination, and the effective date of a `non_renewal_notice`; attaching one and calling `ContractStatusRefresher::refresh()` (or `TermsRecorder::set()` for its terms) is all status needs. `HistoryFlags::apply()` re-evaluates the flags for any history. |
| Template field term roles | Reads values from the completed envelope when the recorder attaches it. |

Not yet done: moving an instrument between contracts, re-evaluating flags when terms change,
pruning upload-first uploads that were never used, and covering imported documents in
`esign:artifacts:verify`.

Writing a contract is for owners, admins and senders (`manageContracts` on the web,
`contracts:write` on the API); the auditor stays read-only. Recording terms and importing are
such writes; recording a notice and moving an instrument will use the same permission.

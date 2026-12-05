# Contracts

An envelope ends at `completed`. A contract is what comes after: the agreement that envelope
executed, followed through the documents that later change it. This module records that
layer without changing how anything is signed.

Issue [#226](https://github.com/bherila/e-sign/issues/226), part of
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
  envelope belongs to at most one instrument) or `imported`. It carries the executed and
  effective dates and who attached it (actor kind, id and label — the API shows the kind and
  label only).

**Status** is derived from the history, never set by a person. Only `active` exists today;
the column is a string, so later statuses (`pending`, `expiring`, `expired`, `terminated`,
`superseded`) need no migration. A client should treat a status it does not recognise as
informational.

**Flags** are a JSON object keyed by flag, each with the reason and when it was raised.
`original_not_on_file` and `history_needs_review` are defined; nothing raises them yet,
because nothing yet records a history that could be incomplete or out of order. A messy
history is flagged rather than refused.

**`ended_at`** is null while a contract is in force. Nothing sets it yet: expiry and
termination arrive with contract terms. Retention counts from it (below).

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

## Retention and legal hold

- A contract that has not ended keeps the envelope of every instrument, however old.
- Once a contract has ended, the executed-documents window counts from `ended_at`: an
  envelope is a candidate only when its own completion and its contract's end are both older
  than the window.
- A legal hold on the contract protects every instrument's envelope — in the sweep, the blob
  purge, and a privacy erasure.
- An envelope that belongs to no contract is retained exactly as before.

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
  `/workspaces/{workspace}/contracts` lists them, newest first, with status chips and
  counterparty and reference search; the detail page shows the counterparties and each
  document with a link to the agreement that executed it.
- **API:** `GET /api/v1/contracts` and `GET /api/v1/contracts/{contract}`, scope
  `contracts:read`. See [`docs/api/native-v1.md`](../api/native-v1.md#listing-contracts).

## What comes next

This is the first of five pieces. The seams they build on:

| Piece | Builds on |
|---|---|
| Terms and derived status | `ContractStatus` gains cases; a daily job materializes status and sets `ended_at` on expiry or termination, which is all retention needs. Webhooks go through the existing outbox. |
| Import | `InstrumentSource::Imported` exists; an imported instrument adds its own nullable reference column beside `envelope_id`. `ContractFlag` already names the two history flags. |
| Amendments, renewals, terminations | `InstrumentKind` already has every kind, and `sequence` orders the history. An envelope sent against a contract attaches on completion instead of creating a new one — the recorder is the one place that decides. |
| Template field term roles | Reads values from the completed envelope when the recorder attaches it. |

Writing a contract (import, recording a notice, moving an instrument) will be for owners,
admins and senders; the auditor stays read-only.

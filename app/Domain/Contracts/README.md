# Contracts

See docs/ARCHITECTURE.md for where this module sits and docs/contracts/README.md for how it
works. Keep cross-module calls behind interfaces.

- `Models/` — `Contract` and `ContractInstrument`. Public ids are ULIDs; internal ids never
  leave the process.
- `Enums/` — status, instrument kind, instrument source, and the history flags. Status is a
  string column: a new case needs no migration.
- `ContractRecorder` — the one place a completed envelope becomes a contract. Idempotent on
  the envelope.
- `ContractRecordingTrigger` + `Jobs/RecordEnvelopeContract` — the completion hook. The
  trigger is an `EnvelopeEventSink` appended by `App\Providers\ContractsServiceProvider`; it
  queues the job after the completion commits and never throws.
- `Console/` — `esign:contracts:backfill` (also scheduled hourly) and `esign:contracts:hold`.
- `ContractLegalHold` — the contract-level hold.
- `Privacy/ContractCounterpartyEraser` — this module's answer to Evidence's
  `RecipientContactCopies` port: a privacy erasure of a signer rewrites their entry in the
  counterparties copied from that envelope.
- `Retention/ContractRetentionAnchors` — this module's answer to Evidence's
  `RetentionAnchors` port.

## Two rules that are easy to undo by accident

- **Nothing below this module names it.** Signing learns nothing about contracts: the
  provider composes the trigger into Signing's sink, and Evidence declares the retention port
  that this module implements. `tests/Unit/Preparation/ModuleDirectionTest.php` fails on a
  `use App\Domain\Contracts\...` anywhere in Identity, Preparation, Signing, Evidence or
  Delivery.
- **Recording a contract must never break or delay a completion.** The trigger does no work
  inside the completion transaction, swallows a dispatch failure, and leaves the rest to the
  job and the hourly backfill. A change that makes the trigger write inside the transaction
  makes a contracts bug a signing outage.

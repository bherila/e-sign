# Release gates: what proves each one

Every row of [`docs/HANDOFF.md`](../HANDOFF.md) section 14, mapped to the test or CI job that
establishes it — or to an explicit **not yet proven** with the issue that owns it.

Written for issue [#41](https://github.com/bherila/e-sign/issues/41), alongside
[`docs/assurance.md`](../assurance.md) and
[`docs/security/review-2026-09.md`](review-2026-09.md).

**How to read it.** A gate is *proven* only when something in CI fails if it stops being true.
A gate that is upheld by careful code and no assertion is **not proven**, and is listed that way
however good the code is — that distinction is the whole point of the document. Where a gate is
partly proven, the table says which part.

**State of the union.** Of fifteen gates: **ten proven** (1, 2, 3, 4, 5, 6, 7, 8, 10, 12), **four
partly proven** (9, 11, 14, 15), **one not yet proven** (13 migration). Gate 2 moved on
2026-09-08 when the `pades-profile` job landed; see [`docs/stage0/pades-profile.md`](../stage0/pades-profile.md).
Nothing here should be read as a claim that this product is ready for a first production use; `docs/HANDOFF.md`'s status line and `docs/assurance.md` say what it is.

---

## What runs, and when

`.github/workflows/ci.yml` on every pull request and every push to `main`, with a `changes` job
gating the rest by touched path:

| Job | Runs when | What it does |
|---|---|---|
| `test` | frontend or backend changed | PHP 8.5 (the supported runtime; `composer.json` requires `^8.5`). Frontend: `tsc --noEmit`, `oxlint --type-aware`, `jest`. Backend: `pint --parallel --test`, then `composer test` (`artisan test --parallel`, the `Unit`, `Feature` and `EndToEnd` suites on in-memory SQLite). |
| `database` | backend changed | `php artisan migrate --force` and the feature suite against disposable **MySQL 8.4**, **MariaDB 11.4**, and **MariaDB 10.6** service containers, PHP 8.5. |
| `licenses` | dependency manifests changed | Production-only installs, `composer licenses` + `pnpm licenses`, checked against an allowlist; builds and uploads an SBOM. Not a vulnerability check. |
| `compose-e2e` | frontend, backend or Docker changed | The production image's web and worker roles against MySQL 8.4 and Garage: one agreement signed end to end over HTTP, the worker killed mid-finalization and recovered, the sealed PDF verified from Garage (`scripts/e2e/compose-smoke.sh`). |
| `cpanel-e2e` | frontend or backend changed | The release bundle under PHP-FPM and the two documented cron lines against MySQL 8.4, documents on local disk: the same scenario (`scripts/e2e/scenario.sh`), with the bounded worker killed mid-finalization and recovered by cron alone; then the documented backup, the instance destroyed, and the restore drill in a fresh environment (`scripts/e2e/cpanel-smoke.sh`). |
| `audit` | dependency manifests changed, **and weekly on a schedule** | `composer audit` + `pnpm audit`, checked against `.audit-allowlist.json` by `scripts/check-audit.php`. Scheduled as well as diff-gated, because an advisory database gains entries after a merge rather than when a lock file changes. |
| `image` | backend, frontend, or docker changed | Builds the production image and smoke-tests the **web** role (`/up`, then `esign-healthcheck`), document isolation under FPM, **role dispatch** (`artisan`, `worker --stop-when-empty`) and the **scheduler** role, with `APP_ENV=production APP_DEBUG=false`; then checks the production Compose example's key-mount, OAuth-key, worker-memory, hardening and role contract, and resolves the standalone Compose example and checks its three roles. |
| `seal-candidates` | backend or docker changed | PHP 8.5, runs `scripts/seal-candidates.sh generate`: seals every validation artifact once with the change under test into a scratch directory, writes `SHA256SUMS`, and publishes the set as the `seal-candidates` artifact. The digest of `SHA256SUMS` is a job output, so the validators can tell a substituted manifest from the real one. |
| `validation` | backend or docker changed | Installs the current pyHanko + `pyhanko-cli` (unpinned, so a validator release is picked up), downloads `seal-candidates`, runs `scripts/seal-candidates.sh verify` against the published digest (every file's SHA-256, no unlisted file), then `scripts/validate-seal.sh --dir` over those exact bytes against the `manifest.tsv` sealed with them. Uploads the validator output. |
| `pades-profile` | backend or docker changed | Temurin JDK 21. Downloads and verifies the same `seal-candidates` set, then runs `scripts/validate-pades-profile.sh --dir` over it, and `scripts/validate-pades-profile.sh` over the committed specimens as a regression corpus: European Commission **DSS 6.5** (no resealing, no PHP), matched against `tests/Fixtures/validation/pades-profile-manifest.tsv` on level *and* conclusion. Both validators therefore judge one artifact set, sealed by the candidate code. A separate job from `validation` on purpose, so a JVM or Maven Central problem cannot mask a pyHanko regression. Uploads DSS's reports. |
| `auth-manager-integration` | backend changed | auth-manager's real delegated-access transport, from its `main` branch, against this commit over HTTPS, each on its own database in one disposable MySQL container (`docs/operations/delegated-access.md`). |
| `result` | always | Aggregating gate; fails if any of the above failed or was cancelled. |

`deploy.yml` (a plain Linux host, off until `DEPLOY_ENABLED`) runs the suite, then calls the
pinned shared deployment action for guarded rsync, migrations, the cron pause and generic health
checks. It follows that with `esign:doctor` and the authenticated document-isolation readiness
probe ([.github/workflows/README.md](../../.github/workflows/README.md)).
`publish-image.yml` and `release-bundle.yml` publish artifacts and attach an SBOM.
`publish-image.yml` also attests build provenance and the SBOM to the published manifest
digest, verifiable with `gh attestation verify` (DOCKER.md, "Provenance and SBOM").

Local gate, from `TESTING.AGENTS.md`: `./vendor/bin/pint --parallel --test && composer test`, and
for frontend changes `pnpm run type-check && pnpm run lint && pnpm run test && pnpm run build`.

---

## The gates

### 1. Crypto and trust — **proven**

> Positive artifacts validate with known configured trust; modified content, forged CMS, wrong
> keys, truncated PDFs, and unexpected revisions fail. An embedded certificate alone is not
> automatically trusted.

| Proof | Where |
|---|---|
| Eight committed artifacts validated by pyHanko, each against a **required outcome** in a manifest — matched on the stated verdict, not the exit status | `validation` CI job, `scripts/validate-seal.sh`, `tests/Fixtures/validation/manifest.tsv`, `tests/Feature/Evidence/ValidationFixturesTest.php` |
| Modified content, over-claimed `/ByteRange`, truncation, an appended incremental revision, a spliced foreign CMS, and an untrusted signer each required to fail | `tests/Feature/Evidence/SealedArtifactTamperingTest.php` (9 cases), same manifest |
| An untrusted TSA required to fail on TSA trust alone, so "signed" is not confused with "trusted" | `sealed-b-t-untrusted-tsa.pdf`, required `invalid` |
| B-T reached offline against a local RFC 3161 authority, and a bad response — empty, malformed, a `rejection` status, trailing bytes, another request's imprint or nonce, an altered signature, an expired TSA certificate — each failing the seal with no artifact and no downgrade to B-B; never skipped | `tests/Feature/Evidence/TimestampResponseRejectionTest.php` (9 cases), `tests/Support/FakeTimestampAuthority.php` |
| The sealer re-reads its own output and refuses an artifact below the requested level, or signed by other material | `tests/Feature/Evidence/TcLibPdfSealerTest.php` |
| Unusable material — expired, mismatched key, wrong passphrase, unsupported digest, absent — each a typed exception | `tests/Unit/Evidence/SealMaterialTest.php` |

### 2. PAdES profile — **proven**

> Local DSS/profile checks and explicit requirement fixtures establish the claimed output level.
> A generic "signature valid" result alone is insufficient.

| Part | Status |
|---|---|
| Cryptographic and trust validation of every artifact | proven — `validation` job |
| In-process assertion that the produced artifact reaches the requested level | proven — `ArtifactValidator`, and `EnvelopeFinalizer` checks it independently of the sealer |
| **Profile-level conformance against ETSI EN 319 142-1** | **proven** — `pades-profile` job |

| Proof | Where |
|---|---|
| European Commission **DSS 6.5** reports `PAdES_BASELINE_B` for both B-B artifacts and `PAdES_BASELINE_T` for both B-T artifacts, matched **exactly** against a manifest on every run | `pades-profile` CI job, `scripts/validate-pades-profile.sh`, `tests/Fixtures/validation/pades-profile-manifest.tsv` |
| The level is DSS's structural verdict, not a restatement of "the signature verified": a signature that were a bare PKCS#7 rather than a conformant baseline signature reports `PKCS7_B` or `PDF_NOT_ETSI` instead | `tools/dss/src/main/java/PadesProfileCheck.java`; the reported levels are identical under DSS's stock policy and the pinned one, so no policy edit produces them |
| DSS's AdES conclusion is matched exactly too, per artifact, so the negatives cannot pass by reporting the right level with the wrong verdict | same manifest, `conclusion` column |
| Each signature timestamp's own conclusion is matched separately, so "B-T" and "the timestamp is trustworthy" cannot collapse into one answer | same manifest, `timestamps` column |
| The two seal-key rotation artifacts are each checked under **both** anchors, so the profile verdict is shown to be a property of the signature and not of the reader's trust store: both read `PAdES_BASELINE_B` under either anchor, while the AdES conclusion is `TOTAL_PASSED` only on the diagonal | same manifest, `trust` column (`fixture-only` / `rotation-target-only`) |
| The validation policy is DSS's own default with two edits, each marked inline and diffable against the vendor's original | `tools/dss/validation-policy.xml` |

pyHanko's own documentation states that its ordinary validation is **not a complete structural
PAdES-profile conformance check**, which is why this second job exists rather than another flag
on the first. The two validators share no code, run in separate jobs, and are **not** tuned to
agree: `sealed-b-t-untrusted-tsa.pdf` is required to be INVALID for pyHanko and `TOTAL_PASSED`
for DSS, and the reason is written down.

**Caveats, not gaps in this gate.** Both runs are anchored on a throwaway fixture root, so
neither says anything about trust in the real world. Revocation is unchecked in both, because a
self-issued chain publishes nothing to check (gap 7 in
[`docs/stage0/sealing.md`](../stage0/sealing.md)) — the DSS policy's edit A is the same
relaxation pyHanko gets from `--no-revocation-check`, and must be reverted with it. A
`PAdES_BASELINE_B` verdict is a statement about **format conformance**, never about eIDAS
qualified or advanced status; nothing here claims one.

**Finding, recorded rather than tuned away:** under DSS's *stock* policy,
`negative-incremental-update.pdf` receives the same AdES conclusion as a clean artifact. DSS
sees the appended revision and warns about it, but its `UndefinedChanges` constraint ships at
`WARN`. This service is stricter, so the pinned policy raises it to `FAIL` — the same shape as
the pyHanko finding already in `sealing.md` §5, now confirmed on a second validator.

**Full findings:** [`docs/stage0/pades-profile.md`](../stage0/pades-profile.md).

### 3. PDF fidelity — **proven**

> Rotation, CropBox offsets, mixed sizes, Unicode, forms/annotations, xref streams, scanned
> pages, and unsupported encrypted/already-signed inputs. Preview and final geometry agree.

Synthetic fixtures exist for each named case (`tests/Fixtures/pdf/`: `rotated-pages`,
`cropbox-offset`, `multi-page-mixed-size`, `unicode-embedded-font`, `form-fields-annotations`,
`xref-stream`, `object-stream`, `scanned-image-page`, `user-unit`, `encrypted-aes128`,
`already-signed`, `xfa-form`, `embedded-file`, `javascript-action`), and are exercised by
`tests/Feature/Preparation/PdfImportFidelityTest.php`, `PdfPreflightTest.php`,
`PdfOverlayRenderingTest.php`, and `PdfAnchorResolutionTest.php`. Preview/final geometry agreement
is pinned by `tests/Unit/Preparation/Geometry/` and `resources/js/components/editor/PageTransform.test.ts`
consuming the same page-geometry document.

**Closed (issue #88):** the aggregate decompression budget
(`esign.documents.max_decompressed_bytes`) and the object ceiling charged during parsing now
exist, with a fixture corpus for both — `tests/Fixtures/pdf/bombs/` (`single-stream-bomb`,
`many-small-streams-bomb`, `deep-nesting-bomb`, `object-count-bomb`, and the
`large-legitimate-control` that must still pass), generated by
`tests/Fixtures/pdf/generate-bombs.php` and exercised by
`tests/Feature/Preparation/PdfPreflightLimitsTest.php`. See
[`review-2026-09.md`](review-2026-09.md) U-1 and U-2, including the residuals that remain.

### 4. JSON / editor — **proven**

> Round trip without coordinate drift; numeric/keyboard editing; recipient ownership;
> unsupported/missing/ambiguous values fail clearly.

`tests/Unit/Preparation/Schema/FieldSchemaRoundTripTest.php` (no drift),
`FieldSchemaValidatorTest.php` and `FieldSchemaContractTest.php` (clear failures),
`tests/Feature/Preparation/FieldEditorPageTest.php` (17 cases), and the Jest suites
`editorReducer.test.ts`, `FieldEditor.test.tsx`, `FieldTable.test.tsx`, `PageTransform.test.ts`,
`fieldSchema.test.ts`, `fieldSchemaContract.test.ts` — the last of which asserts the TypeScript
and PHP schema contracts agree.

### 5. State machine — **proven**

> Wrong-order, duplicate, stale, cancelled/expired, concurrent signer, and finalize/cancel races
> preserve invariants. Required fields and consent cannot be bypassed.

`EnvelopeTransitionMatrixTest` attempts all 95 illegal transitions and asserts the code table
matches `docs/signing/state-machine.md`. `EnvelopeRaceTest` covers cancel-vs-signature in both
directions, complete-vs-fail finalization, expiry losing to a completed finalization, and two
parallel signers. `EnvelopeSigningOrderTest` covers wrong order, stage activation, a signed
recipient signing again in a new session, and decline. `EnvelopeAcceptanceTest` covers stale
material and stale version in both directions, consent substitution, required fields, and — new
in this branch — a required checkbox stored as `false`, a required text field of whitespace, and
acceptance after `expires_at`.

One residual is open and named in [`review-2026-09.md`](review-2026-09.md): S-6 (a genuinely
concurrent double-accept reports a stale review rather than a replay). S-5 (`updateDraft` racing
`send`) is fixed and pinned by
`EnvelopeRaceTest::test_a_recipient_correction_read_before_send_cannot_rewrite_the_invited_address`.

### 6. Artifact durability — **proven**

> Crash before upload, after upload, and around the final DB commit never emits an invalid
> completion or loses the selected final bytes.

`tests/Feature/Evidence/EnvelopeFinalizationTest.php` is the gate: crash before upload, crash
after upload with republish, two concurrent attempts, an envelope that leaves `finalizing`
mid-run, B-T failing closed, a wrong-state attempt recording nothing, and — with a shared spy
log — that `markCompleted` runs **after** the digest read-back. It also greps `app/` for the word
`etag` and fails if it appears.

`tests/EndToEnd/WorkerInterruptionTest.php` adds the consequence a receiver sees: after a worker
is killed inside the publishing transaction and the run is retried, there is exactly **one**
logical `signing_request.completed` and the consumer processed it exactly once. Two would be
worse than none — a receiver that files an executed agreement twice has two of them, and
deduplicating on the event id cannot help when the ids differ because they really are two
events.

**One hole this suite opened is now closed.** `tests/EndToEnd/` found that nothing in `app/`
dispatched `FinalizeEnvelope`, so an envelope reaching `finalizing` waited for a worker nobody
had told ([#94](https://github.com/bherila/e-sign/issues/94)). `FinalizationTrigger` dispatches
it after the last acceptance commits, `esign:finalization:resume` re-dispatches a job that was
lost, and the `finalization_backlog` probe counts the same set — `FinalizationTriggerTest`,
`FinalizationResumeCommandTest`, `FinalizationBacklogProbeTest`, and the end-to-end harness,
which now asserts the application queued the job instead of queueing it itself.

**One hole is recorded rather than closed:** `publish()` does not re-check that its uploaded
objects still exist ([`review-2026-09.md`](review-2026-09.md) B-2). The window is now bounded by
a one-hour floor on the staging pruner's `--older-than`, which is a mitigation and not the fix.

### 7. Webhooks — **proven**

> Raw-body signatures, clock window, secret rotation, stable event IDs, retries, duplicate
> delivery, timeout, lost response, receiver failure, and reordering are tested.

`tests/Feature/Delivery/Webhooks/DeliverWebhookTest.php` covers the signature over exact bytes, a
fresh timestamp per attempt with a stable event id, rotation overlap and expiry, the retry
schedule and exhaustion with auto-disable, 4xx vs 5xx vs 408/429, a timeout recorded without a
status, a credential-echoing body redacted, truncation, an endpoint disabled after queueing, an
already-settled attempt never re-sent, a destination that starts resolving internally refused at
send time, and replay as a new attempt of the same event. `OutboxWriterTest` covers atomic
outbox writes; `WebhookSignerTest` and `RetryScheduleTest` cover the primitives;
`WebhookTransportOptionsTest` pins redirects off at every layer and the connection pinned.
`tests/Unit/Delivery/DestinationPolicyTest.php` is the SSRF matrix, extended in this branch with
IPv4-translated, multicast, and non-ASCII-host cases.

`tests/EndToEnd/WebhookReliabilityTest.php` re-runs the same failure modes against a **real
receiver** on a route registered inside the test, which verifies the signature itself with an
independent HMAC implementation and keeps its own inbox: a 500 then success, a lost response, a
request that never arrives, three events handed over newest-first, a replay, a rotation overlap
in both directions, and a body that cannot be verified answered 400 rather than 500. The
difference from `DeliverWebhookTest` is that "the retry carries a fresh timestamp" is now
asserted by something that would reject the request if it did not.

Replay protection *inside* the receiver's window is explicitly the receiver's, and
`docs/delivery/webhooks.md` says so. Every idempotence assertion in the end-to-end suite is
therefore an assertion about the synthetic consumer's own inbox, not a claim that the sender
deduplicates.

### 8. Isolation — **proven**

> Cross-workspace access through IDs, aliases, JSON, downloads, queues, service keys, editor
> routes, and webhook replay is denied.

| Surface | Proof |
|---|---|
| IDs, slugs, autoincrement ids, route binding, memberships, service credentials | `tests/Feature/Identity/CrossWorkspaceIsolationTest.php` (14 cases) |
| Native API: envelopes, templates and versions, a body-supplied `document_id`, webhook endpoints, events, `/me` | `tests/Feature/Integration/Native/NativeApiIsolationTest.php` |
| Scope matrix over the whole `/api/v1` route surface, each route with a credential holding every *other* scope | `tests/Feature/Integration/Native/NativeApiAuthTest.php` |
| Documents, templates, and editor routes | `DocumentHttpTest`, `TemplateHttpTest`, `FieldEditorPageTest` — each asserts another workspace's resource is a 404 |
| Guest sessions scoped to one envelope | `tests/Feature/Signing/GuestSigningSessionScopeTest.php` |
| The Firma compatibility facade: another workspace's id on every endpoint, the profile scope alone granting no reads, a read-only credential refused a cancel, the template scope enforced on both create routes | `tests/Feature/Integration/Firma/FirmaAuthTest.php` (12 cases) — merged as [#33](https://github.com/bherila/e-sign/issues/33) |
| Artifact downloads: another tenant's artifact id is a 404, and an unpublished artifact is invisible and unfetchable | `tests/Feature/Integration/Native/NativeApiFinalizedArtifactTest.php`; `ArtifactLocator` is bound to `FinalizedArtifactLocator` |
| A facade download link is a signed capability naming one document of one signing request, and no disk name or object path appears in it | `tests/Feature/Integration/Firma/FirmaDownloadTest.php`, `tests/EndToEnd/StoragePortabilityTest.php` |

`NativeApiAuthTest::scopedRoutes()` is a hand-maintained list. `OpenApiContractTest` guards
route↔document drift bidirectionally, but nothing guards route↔scope-matrix drift, so a new route
added with no scope would slip past unless somebody also adds a row. Worth a structural
assertion.

### 9. SSO — **partly proven**

> Real browser callback flow; PKCE/state failures; issuer/subject binding; bootstrap; disabled
> grants; local roles; no shared parent-domain sessions.

| Part | Status |
|---|---|
| Authorization-code start with state and PKCE | proven — `OAuthLoginTest` |
| Mismatched state, absent session state, rejected code, unusable identity response, replayed callback, disabled account | proven — `OAuthLoginTest` (6 cases) |
| Issuer + subject binding, and that email is never an account-linking key | proven — `OAuthLoginTest::test_a_second_subject_reporting_the_same_address_becomes_a_second_account`, `…_a_local_account_with_the_same_address_is_not_adopted` |
| First login is never an administrator; bootstrap is an explicit command | proven — `OAuthLoginTest::test_an_unknown_subject_is_admitted_and_given_no_workspace_at_all`, `BootstrapOwnerCommandTest` |
| Local roles and permissions | proven — `WorkspacePolicyTest`, `WorkspaceRoleTest`, `MembershipRemovalTest` |
| No shared parent-domain session | proven — `tests/Feature/Auth/SessionCookieTest.php`, `config/session.php` (`domain` null, distinct cookie name) |
| **A real browser callback against a real issuer** | **not proven.** Every test above drives the callback through the framework's HTTP kernel with a stubbed provider. Issue [#44](https://github.com/bherila/e-sign/issues/44) owns registering the client and completing an actual browser login. |
| **Re-checking disablement and entitlement within a documented revocation window** | **not proven** — the contract is documented, the periodic re-check is not implemented |

### 10. Guest signing — **proven**

> Mail-preview GETs harmless; token expiry/rotation; OTP rate limits; no unauthorized use of
> public recipient IDs; CSRF and return-URL protections.

`HarmlessGetTest` fetches every GET twice and diffs the envelope, every recipient, every field
value, every attestation, every invitation, every OTP challenge, and the outbox — and pins the
list of GET route names so a fifth forces a decision. `GuestCredentialsTest` and
`InvitationIssuanceTest` cover entropy, hashing, expiry, one-shot consumption, and
revoke-on-reissue. `GuestSigningOtpTest` covers the attempt ceiling, burning, expiry, and both
issuance limiters. `LegacyRecipientResolverTest` covers the identical-response property, the
per-client limit, purpose separation, and — new in this branch — that exhausting the per-address
ceiling does not confirm the address. `SigningSecurityHeadersTest` asserts the headers, the
policy, that every POST gathers CSRF protection, and with `Log::spy()` that a full sequence logs
nothing at all. `ReturnUrlPolicyTest` covers the allowlist.

The resolver's `GET` used to be an unthrottled existence oracle against an 80-bit identifier
([`review-2026-09.md`](review-2026-09.md) G-3); it is now fixed (this change).
`LegacyRecipientResolverTest` pins that an unknown identifier gets the same form, the same
POST answers and the same per-client budgets as a real one, and that the form is limited per
client address; `SigningRoutePatternsTest` pins every guest route's parameter patterns.

### 11. Runtime portability — **partly proven**

> Same supported functional flow on PHP baseline with MySQL+cron and without a remote signing
> service; Docker worker variant also tested.

| Part | Status |
|---|---|
| PHP 8.5 | proven — the `test` job |
| MySQL 8.4, MariaDB 11.4, MariaDB 10.6: migrations and the whole feature suite | proven — the `database` job |
| Cron-driven bounded queue work with a database lease | proven — `WorkBoundedCommandTest`, `WorkerLeaseManagerTest` |
| No remote signing service in the path | proven by construction — sealing is in-process; the only outbound calls are the TSA and webhooks, both through `DestinationPolicy` |
| Docker image builds; web role answers `/up` and `esign-healthcheck`; role dispatch works | proven — the `image` job |
| cPanel runtime diagnostics | proven — `DoctorCommandTest`, `PhpRuntimeProbeTest`, `WebPhpVersionProbeTest`, `ResourceLimitsProbeTest`, `WritablePathsProbeTest` |
| The functional flow such a smoke test would run — authenticate with a service credential, prepare, invite, sign, seal, download, validate, deliver a **verified** webhook, and recover after a worker interruption — end to end, on PHP 8.5 and all three database engines | proven — `tests/EndToEnd/` (25 cases), which runs inside the `test` and `database` jobs. Finalization is now started by the application rather than by the harness ([#94](https://github.com/bherila/e-sign/issues/94)); the suite asserts the job was queued and then runs it, as a worker would. |
| **That same flow on a deployment profile** | **proven on both profiles**, by one scenario (`scripts/e2e/scenario.sh`) run in two jobs. **Docker:** the `compose-e2e` job (issue [#37](https://github.com/bherila/e-sign/issues/37), `scripts/e2e/compose-smoke.sh`) runs the production image's web and worker roles against MySQL 8.4 and Garage, creates and sends one agreement through the Firma facade, signs it as the guest over HTTP with CSRF and cookies, kills the worker with SIGKILL while it is inside the finalization job, recovers it with a fresh worker and `esign:finalization:resume`, and requires exactly one executed PDF whose download hashes to the published digest and whose every artifact `esign:artifacts:verify` re-reads from Garage and re-validates. It found that the worker role served only the `default` queue, so mail was never sent in a Docker deployment; fixed in the same change. **cPanel:** the `cpanel-e2e` job (`scripts/e2e/cpanel-smoke.sh`) builds the release bundle with `scripts/build-release.sh`, installs it as `docs/operations/cpanel.md` does (`.env` from `.env.example`, a dedicated database and user, keys at `0440` outside the application directory, `migrate --force`), serves it with PHP-FPM behind a TLS front, and works it with the two documented cron lines against MySQL 8.4 with documents on the local disk. `esign:doctor` and `/health/ready` must both pass before isolation is switched to `process`. It runs the same scenario; the bounded worker is killed with SIGKILL inside the finalization job and nothing is run by hand: ticks must refuse to start a second worker while the dead one's lease is live, a later tick takes the expired lease over and retires the killed attempt, and the scheduled `finalization:resume` sweep re-queues the envelope. The stand-ins are stated in the script: nginx for the account's Apache vhost, a shell loop for the cron daemon, with the worker line ticked faster than once a minute. |
| **A host without pcntl / process-spawning** | **not proven** — claimed support, no CI entry |

### 12. Independence — **proven**

> Block Firma/DocuSign hosts: new workflows still complete. Use local SMTP/storage configuration
> to prove Brevo/Garage are swappable. No CDN/analytics is required.

| Part | Status |
|---|---|
| No third-party origin on the signing surface, asserted on the emitted header and on the rendered page | proven — `SigningSecurityHeadersTest::test_the_signing_page_loads_nothing_from_another_origin`, `…_the_global_analytics_policy_does_not_reach_a_signing_page` |
| No third-party origin **anywhere** | proven, new in this branch — `SecurityHeadersTest::test_the_emitted_policy_is_the_configured_one_and_admits_no_third_party_origin` asserts the emitted policy contains no `https://` at all |
| PDF.js served locally | proven — bundled worker and copied runtime resources; the policy admits no CDN |
| Storage is swappable | proven — the whole suite runs on the local driver via `Storage::fake`; `config/filesystems.php` selects s3 by configuration and no code branches on the driver |
| The same publication runs on a **second, non-local adapter**, with identical digests and identical bytes read back through `get()` and `readStream()`, and the retained original byte-identical across both | proven, new in this branch — `tests/EndToEnd/StoragePortabilityTest.php` against `InMemoryObjectStore`, a flat key space with no directories |
| Mail is swappable | proven — the suite runs on the array mailer; `ProductionMailerGuard` refuses a `log` mailer in production rather than counting it as delivery |
| The invitation the array mailer produced carries a working signing link, and reaches `sent_to_provider` rather than `delivered` | proven, new in this branch — `tests/EndToEnd/IndependenceTest.php`, which then drives the guest flow from exactly that link |
| **A run with Firma/DocuSign hosts blocked, in which new workflows still complete** | **proven, new in this branch** — `tests/EndToEnd/` runs entirely under `Http::preventStrayRequests()` with one fake matching the synthetic consumer's own endpoint. Firma hosts, DocuSign hosts, a CDN and an analytics beacon are each asserted to raise; a complete workflow then runs under the same fence and the only URL on the wire is the consumer's callback. |

**Caveat, not a gap in this gate:** the fence is at the *process* level, not the network level. It
cannot see a socket opened outside the HTTP client, which in this application is exactly one
thing — `HttpTimestampAuthority`, which reaches the network through Guzzle directly. That is why
the end-to-end suite binds a refusing timestamp authority rather than relying on the fence, and
why B-T is not exercised there. A CI job with egress blocked at the network layer would be a
strictly stronger statement and does not exist.

### 13. Migration — **not yet proven**

> Existing Firma requests remain on Firma; imported executed PDFs are byte-preserved; new
> self-hosted requests reconcile and retain all four artifact types.

| Part | Status |
|---|---|
| An imported executed PDF is never re-rendered or re-sealed | proven in principle — `TcLibPdfSealerTest::test_it_leaves_the_input_bytes_untouched`, and `docs/stage0/sealing.md` records that an already-signed input cannot be counter-sealed, so imports must stay unsealed |
| Captured Firma fixtures are shape-checked and contain no real identifiers | proven — `tests/Feature/Compatibility/FirmaFixtureShapeTest.php` |
| **Import of an executed Firma document, with the vendor hash retained separately from this application's own digest** | **not proven** — no import path exists |
| **Reconciliation, and retaining all four artifact types for a migrated request** | **not proven** |
| **Existing requests remaining on Firma** | **not proven** — a consumer-side property |
| The four pilot workflows of `docs/HANDOFF.md` §15 — platform NDA, practice NDA, order form, data destruction — driven against the self-hosted provider by a synthetic consumer, including recipient-signature timing, countersigning, polling reconciliation, cancellation, download, and retention of all three published artifacts | proven, new in this branch — `tests/EndToEnd/` |

**Owners:** [#42](https://github.com/bherila/e-sign/issues/42) and
[#43](https://github.com/bherila/e-sign/issues/43) (consumer migration),
[#33](https://github.com/bherila/e-sign/issues/33) (the facade),
[#36](https://github.com/bherila/e-sign/issues/36) (end-to-end contract tests with a synthetic
consumer).

### 14. Recovery and maintenance — **partly proven**

> Restore verifies old artifacts; key rotation preserves historical verification; pending
> finalization and webhook failures are visible and replayable.

| Part | Status |
|---|---|
| A restore drill verifies restored documents against their recorded digests, with outbound mail and webhooks suppressed at both the enqueue and the send end | proven — `tests/Feature/Evidence/Retention/BackupRestoreDrillTest.php`, `RestoreDrill` |
| The drill covers every retained object class — original uploads, document revisions, template documents, envelope documents, imported contract files, pending import uploads, workspace logos and published artifacts — from a typed inventory with explicit, counted exemptions for material retention removed on purpose; removing or corrupting one object of any class fails it, and an unmapped storage column fails the build | proven — `tests/Feature/Evidence/Retention/RetainedObjectInventoryTest.php`, `App\Domain\Evidence\Retention\Inventory`, [`docs/operations/backups.md`](../operations/backups.md) |
| Artifact integrity verification by streaming re-hash | proven — `tests/Feature/Evidence/Retention/ArtifactIntegrityTest.php`, `esign:artifacts:verify` (scheduled) |
| Key rotation preserves historical verification: a key id is recorded on every artifact and the certificate for every key id is retained | proven — `tests/Feature/Evidence/SealKeyManagementTest.php`, `docs/operations/seal-key-management.md` |
| A rotation is exercised in the suite: seal under key A, rotate to key B, seal again, and both artifacts still verify — each against its own certificate, resolved from the key id the artifact recorded and never from the active configuration | proven — `tests/Feature/Evidence/SealRotationDrillTest.php` (in-process), and independently in CI's `validation` job, where pyHanko must judge each artifact VALID against its own key's anchor and INVALID against the other's (`tests/Fixtures/validation/manifest.tsv`) |
| The same discrimination, on a second independent validator, plus the fact that a rotation does not change the artifacts' profile: DSS reports `PAdES_BASELINE_B` for both rotation artifacts under **either** anchor, and `TOTAL_PASSED` only under the artifact's own | proven — `pades-profile` job, `tests/Fixtures/validation/pades-profile-manifest.tsv`, and [`docs/stage0/pades-profile.md`](../stage0/pades-profile.md) §3.1 |
| A deployment that can no longer resolve an artifact's seal key id says so rather than passing quietly | proven — `esign:artifacts:verify` counts it as `unresolvable_keys` and exits non-zero; the `signing_material` probe fails; both pinned in `SealRotationDrillTest` |
| New material is checked before the environment changes, and material that would produce unattributable artifacts is refused | proven — `esign:seal:rotate` (`App\Domain\Evidence\Sealing\Console\RotateSealCommand`), `SealRotationDrillTest` |
| Webhook backlog visible and replayable; a disabled endpoint is a visible state | proven — `WebhookConsoleTest`, `WebhookBacklogProbeTest`, `esign:webhook:replay` |
| Mail backlog visible and resendable | proven — `MailConsoleCommandTest`, `MailBacklogProbeTest` |
| Pending finalization visible, and started | proven — `finalization_runs`, the `finalization_backlog` probe, and `esign:finalization:resume`, which re-dispatches a finalization whose queued job never ran; `FinalizationBacklogProbeTest`, `FinalizationResumeCommandTest` |
| A restore drill exercised against a real backup, taken by the documented procedure | proven in CI on a throwaway install — the `cpanel-e2e` job takes `mysqldump`, `esign:backup:manifest` and a copy of the documents directory after a completed agreement, destroys the database, documents and install, and restores into a fresh drill environment (`APP_ENV=drill`, `ESIGN_RESTORE_DRILL=1`, another database, certificates and no private key). `esign:restore:verify` must fail while the documents are missing and pass once they are back, `esign:artifacts:verify` must pass, and the executed PDF must download from the restored copy with its recorded digest. Running it corrected the runbook: the dump's `--databases` would have restored into the original database name, the drill's bucket variables were not the ones the documents disk reads, and verification needs the seal certificates registered. |
| **The same drill against a production backup, and against an object-store (S3) bucket copy** | **not proven** — the CI drill uses the local documents disk of an install created minutes earlier |
| **Key rotation exercised end to end on a deployment** | **not proven** — the command and the invariants are tested; no deployment has rotated |

### 15. Accessibility and legal readiness — **partly proven**

> Keyboard/mobile signer flow, accessible signature alternative, approved consent/copy/retention
> process, and honest assurance documentation.

| Part | Status |
|---|---|
| **Honest assurance documentation** | **proven, and it is what this branch adds** — [`docs/assurance.md`](../assurance.md), linked from `README.md` and `docs/HANDOFF.md`'s status line |
| An accessible signature alternative: typing is the default path, not a fallback | proven by construction and by the rendered page — the typed tab is the one that opens, and `docs/signing/guest-access.md` records the reasoning |
| The consent notice is a reviewed repository file, versioned, snapshotted on the envelope, and checked at acceptance — including, new in this branch, that the text on disk is the version the envelope names | proven — `GuestSigningAcceptanceTest`, `EnvelopeAcceptanceTest` |
| A default retention policy that deletes nothing until an operator configures one | proven — `RetentionSweepTest` (unset, `''`, and `'0'` each leave an executed envelope alone) |
| **Keyboard and mobile signer flow verified against a real browser** | **not proven.** The Jest suites cover the reducers and the field table; there is no browser-driven or axe-style check, and no viewport test. |
| **Counsel's approval of the consent text, signer authority, access/copy, and retention** | **not proven, and not a software gate.** `docs/assurance.md` §8 lists what needs approving. |

---

## Deployment hardening: evidence per exit criterion

Issue [#37](https://github.com/bherila/e-sign/issues/37) tracks deployment hardening. This table
records what CI proves for each of its exit criteria, and what only a real deployment can show.
"Modeled" means CI builds a stand-in for the profile; it says nothing about a real hosting account
or a real backup. A criterion is closed on the issue, by the owner, against this record and a
named green CI run on the candidate commit.

| Criterion | What CI proves | Where | Not proven here |
|---|---|---|---|
| **Image supply and reproducibility** | Every base image is pinned by multi-arch index digest, and the apt layer installs from one dated `snapshot.debian.org` timestamp. The test fails if either pin is lost. The published digest carries build-provenance and SBOM attestations. | `BaseImagePinTest`, `scripts/refresh-base-image-digests.sh`, `publish-image.yml`, DOCKER.md ("Provenance and SBOM") | Bit-for-bit reproducibility, which the owner decided on 2026-12-11 is not required: the bar is pinned inputs plus provenance, as above. Two builds of one commit install the same inputs, but file timestamps and layer metadata are not normalised, so they need not produce the same digest. The `dev` target's NodeSource repository is unpinned; it never reaches the production image. |
| **Compose examples: three roles, non-root, keys only in the role that uses them** | The production target runs as `www-data`. The `image` job runs the web, worker and scheduler roles. It resolves `docker-compose.prod.example.yml` and fails unless `/etc/esign/keys` (the seal key) reaches `esign-worker` alone and read-only, the agent OAuth signing pair (`/etc/esign/oauth.env`) reaches `esign` (web) alone, every service is read-only with all capabilities dropped, `esign-worker` has at least 1.5 GiB of container memory for its 1280M PHP limit, only the web role publishes a port (on loopback), and each service runs its role. It also resolves the standalone `docker-compose.yml` and checks its three roles. `BaseImagePinTest` requires every third-party image in the Compose files to be pinned by digest; `WorkerMemoryLimitTest` that the worker alone runs with 1280M and the others with 512M. The OAuth pair is needed only in web requests: no job, scheduled command or migration issues, verifies or revokes a token, and the scheduler's OAuth prunes run without it (`OAuthBookkeepingWithoutKeysTest`). | `ci.yml` `image` job, `BaseImagePinTest`, `WorkerMemoryLimitTest`, `OAuthBookkeepingWithoutKeysTest` | The production example is checked as configuration, not started: `compose-e2e` runs its own stack (`tests/EndToEnd/compose`), which has the same key isolation, both keys, and checks that its worker holds no OAuth key while the agent walk-through runs. The standalone stack is never started in CI. Whether a deployment's own env files keep `PASSPORT_*` out of `esign.env` is the operator's: [`oauth-activation.md`](../operations/oauth-activation.md#keys) gives the checks. |
| **Both profiles pass the same end-to-end smoke test, including recovery after worker interruption** | One scenario (`scripts/e2e/scenario.sh`) on both profiles. The worker is killed with SIGKILL inside the finalization job, and the envelope must still finish with exactly one executed PDF whose download matches its digest. On Docker, the production image's web and worker roles run against MySQL 8.4 and Garage. On cPanel, the release bundle runs under PHP-FPM and the two documented cron lines, which recover the envelope with no manual step. | `compose-e2e` (`scripts/e2e/compose-smoke.sh`), `cpanel-e2e` (`scripts/e2e/cpanel-smoke.sh`); gate 11 | Both profiles are modeled: the cPanel job uses nginx for the account's Apache vhost and a shell loop for the cron daemon. The owner decided on 2026-12-11 that the modeled runs meet this criterion; no run on a real hosting account is required for it. |
| **Backup and restore drill with digest and signature re-verification** | The `cpanel-e2e` job takes the documented backup, destroys the instance and restores into a separate drill environment. `esign:restore:verify` must fail while the documents are missing. Once they are back, it and `esign:artifacts:verify` must pass: every retained object class is re-hashed, and the seals are re-validated against their recorded key ids. Soft-deleted envelopes are verified until a purge is decided, and a decided purge is reported as an exemption. | `cpanel-e2e`, `BackupRestoreDrillTest`, `RetainedObjectInventoryTest`; gate 14 | A drill of a real deployed backup, and of an object-store (S3) bucket copy. Record that drill in the form [`backups.md`](../operations/backups.md) step 5 gives. |
| **Durable OAuth revocation** | Ending a connection (a disconnect, a removal, connect turned off) advances its generation, and nothing issued under an earlier one is issued or accepted again, even after a fresh consent ([#279](https://github.com/bherila/e-sign/issues/279), merged as [#289](https://github.com/bherila/e-sign/pull/289)). Deterministic interleavings pin each race: a refresh or code exchange in flight across a disconnect and a fresh consent, a consent approved across connect off and on, a renewal across a removal and rejoin. They also pin that credentials without a generation are refused, and that the migration's one-time stamping is selective and idempotent. The `database` job runs the same tests on MySQL 8.4 and MariaDB 10.6/11.4, where the row locks are real. For refresh-token reuse detection ([#277](https://github.com/bherila/e-sign/pull/277)), a rotated refresh token presented again revokes the whole grant; the test also checks that the family tables exist and their prune is scheduled. With no signing keys every OAuth route answers `404` and service credentials still work. | `DurableAgentRevocationTest`, `ConnectedAgentsTest`, `AgentOAuthTest`, `AgentOAuthDisabledTest`; `database` job | Activation on a real deployment: record it in the form [`oauth-activation.md`](../operations/oauth-activation.md#6-evidence-record) step 6 gives, which also gives the preflight, the activation order, the read-only checks and the rollback limits. A walkthrough with a real agent client ([`mcp-v1.md`](../api/mcp-v1.md#staging-walk-through)), which is a separate record. |
| **Finalization capacity** | Not in the PR gate, which runs only a small harness test. Measured with the manual `capacity.yml` workflow for [#280](https://github.com/bherila/e-sign/issues/280) (closed), and again for the Docker worker at its 1280M limit ([#297](https://github.com/bherila/e-sign/issues/297)): every named workload the set ceilings admit completes with headroom, and the 10,000-page `pages` set is refused at admission by the 1,500-page set limit ([#298](https://github.com/bherila/e-sign/issues/298)), so `php scripts/finalization-capacity.php --profile=docker` exits 0. `WorkerMemoryLimitTest` keeps the image, the Compose example and the harness's `docker` profile at the same limit. | [`docs/operations/capacity.md`](../operations/capacity.md); results in `docs/operations/capacity/finalization-2026-12.{json,csv}` and `finalization-2026-12-docker-1280m.{json,csv}` and `finalization-2026-12-docker-1280m-page-limit.{json,csv}`. | Real hosts, B-T timestamping, remote storage and concurrency (see "Not measured" there). Known limits: a 1,500-page set of 94 MiB completes at 1280M but over the headroom target; a deployment that raises `ESIGN_DOCUMENTS_MAX_SET_PAGES` past 1,500 is unmeasured at 1280M. An out-of-memory crash now ends in `finalization_failed` after `ESIGN_FINALIZATION_MAX_ABANDONED_ATTEMPTS` attempts ([#299](https://github.com/bherila/e-sign/issues/299)) instead of being retried forever. |

---

## Gaps this document is the record of

Ordered by what a first production use would most want closed.

| Gap | Gate | Owner |
|---|---|---|
| Object-stream bodies are parsed in a nested parser instance that does not charge the preflight budget (residual of U-1; covered by the time and memory backstops) | 3 | new — [`review-2026-09.md`](review-2026-09.md) U-1 |
| The hazard scan fails open past depth 32, and on a null-resolving xref entry | 3 | new — [`review-2026-09.md`](review-2026-09.md) U-3, U-4 |
| **No static analysis beyond formatting and `tsc`** (the `composer audit` / `pnpm audit` half of [`review-2026-09.md`](review-2026-09.md) X-13 landed as the `audit` job) | all | new — [`review-2026-09.md`](review-2026-09.md) X-13 |
| `publish()` does not re-check object presence before committing | 6 | new — [`review-2026-09.md`](review-2026-09.md) B-2 |
| No browser-driven accessibility or mobile check | 15 | new |
| Egress is blocked at the process level, not the network level | 12 | new — see the caveat under gate 12 |
| Real browser SSO callback; entitlement re-check window | 9 | [#44](https://github.com/bherila/e-sign/issues/44) |
| Restore drill run in CI only (local disk, a throwaway install), never against a production backup or an S3 bucket copy; key rotation never exercised on a deployment | 14 | operations |
| Counsel review of consent, authority, access/copy, retention | 15 | not a software gate |

---

## Related

- [`docs/assurance.md`](../assurance.md) — what the product claims and does not.
- [`docs/security/review-2026-09.md`](review-2026-09.md) — the adversarial review behind the new
  entries above.
- [`docs/HANDOFF.md`](../HANDOFF.md) section 14 — the gate table this document answers.
- [`tests/EndToEnd/README.md`](../../tests/EndToEnd/README.md) — the synthetic-consumer suite: what it
  proves, and the six things it explicitly does not.
- [`TESTING.AGENTS.md`](../../TESTING.AGENTS.md) — the local validation contract.

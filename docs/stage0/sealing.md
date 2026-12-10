# Stage 0 finding: PAdES sealing in PHP

**Status:** feasibility established, 2026-09-08. Issues [#7](https://github.com/bherila/e-sign/issues/7)
and [#8](https://github.com/bherila/e-sign/issues/8).

**Verdict: go.** `tecnickcom/tc-lib-pdf` produces PAdES-BASELINE-B and PAdES-BASELINE-T
signatures that an independent validator accepts, on PHP alone, with no bespoke
CMS/ASN.1/byte-range code in this repository. The gate in
[`docs/adr/0004-pdf-engine-candidate.md`](../adr/0004-pdf-engine-candidate.md) is met; no
alternative engine needs evaluating.

Read this alongside the honest-language rule in
[`AGENTS.md`](../../AGENTS.md): what follows is what was *measured*. Where something is
proposed rather than verified, it says so.

## 1. Versions

Measured on the run that produced the committed artifacts.

| Component | Version | Licence |
|---|---|---|
| `tecnickcom/tc-lib-pdf` | 8.73.6 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-pdf-sign` | 2.0.3 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-pdf-parser` | 3.15.2 | LGPL-3.0-or-later |
| PHP | 8.5.10 (CI floor 8.4 at the time; 8.5 since issue #155) | — |
| PHP OpenSSL | OpenSSL 3.6.3 | — |
| pyHanko | 0.37.0 | MIT |
| `pyhanko-cli` | 0.5.0 | MIT |
| `openssl` (fixture generation) | 3.6.4 | — |

The LGPL packages are unmodified Composer dependencies; obligations are recorded in
[`THIRD_PARTY_NOTICES.md`](../../THIRD_PARTY_NOTICES.md). Nothing was vendored or patched.

## 2. What level was reached, and how that was established

| Level | Reached | How |
|---|---|---|
| PAdES-BASELINE-B (B-B) | **yes** | `/SubFilter /ETSI.CAdES.detached`, detached CAdES CMS in the signature dictionary, SHA-256, RSA-3072 PKCS#1 v1.5, `/ByteRange` covering the whole file. pyHanko: *"The signature is cryptographically sound … The signature covers the entire file … judged VALID"* with the fixture root as the only trust anchor. |
| PAdES-BASELINE-T (B-T) | **yes** | B-B plus an RFC 3161 `id-aa-signatureTimeStampToken` obtained live from a public authority. pyHanko: *"This timestamp is backed by a time stamping authority. The timestamp token is cryptographically sound."* |
| B-LT / B-LTA | **not attempted** | The library supports both, but a self-issued certificate publishes no OCSP responder and no CRL distribution point, so a DSS would carry only the certificate bytes and a validator would still report B-T. Out of scope until the seal certificate is CA-issued. |

The claim rests on the produced bytes, not on the option that was requested. Two mechanisms
enforce that:

- `TcLibPdfSealer::seal()` re-reads its own output through `ArtifactValidator` and throws
  `SealFailedException` unless the artifact's own properties reach the requested level.
  A sealer cannot return bytes at a level nothing established.
- `scripts/validate-seal.sh` runs pyHanko, which shares no code with the PHP path, against
  every committed artifact and requires the exact outcome named in
  `tests/Fixtures/validation/manifest.tsv`.

### The two B-T artifacts, and why there are two

Timestamp trust and timestamp soundness are different claims, and the two public
authorities that were tried each demonstrate one of them:

| Endpoint | Transport | TSA certificate trust | pyHanko verdict |
|---|---|---|---|
| `http://timestamp.digicert.com` | plaintext HTTP only — it has no HTTPS listener | chains to DigiCert Trusted Root G4, in the ordinary trust store | **VALID** (`sealed-b-t.pdf`) |
| `https://freetsa.org/tsr` | HTTPS | *"No path to trust anchor found. The TSA certificate is untrusted."* | **INVALID**, on TSA trust alone (`sealed-b-t-untrusted-tsa.pdf`) |

Both artifacts are committed, and the second is deliberately listed in the manifest as
having to fail. It is the concrete form of the rule in `docs/HANDOFF.md` section 9: a
self-hosted or obscure service is not an independent witness merely because it speaks
RFC 3161.

**What "TSA trusted" would require.** A relying party has to be able to build a path from
the TSA certificate in the token to a root it already trusts, with that root asserting the
timestamping purpose. In practice that means one of:

1. a TSA whose root is already in the relying party's store — the DigiCert case above, and
   the only one that needs no configuration anywhere;
2. an explicit trust list, distributing the TSA root to every validator and viewer that
   must accept these artifacts — operationally the same problem as distributing a private
   seal root;
3. a qualified trust service under an EU trusted list, which brings its own contractual and
   supervisory arrangements and is not something an operator can self-assert.

None of these is a code change. The application validates the token and fails closed on a
bad one; it does not and cannot vouch for the authority.

`freetsa.org` additionally needs `ESIGN_TSA_ALLOW_SHA1_TOKEN=true`, because it still names
its certificate with the RFC 2634 `signing-certificate` (v1) attribute, which is SHA-1 by
definition. The relaxation applies to the token check only; the document signature is
SHA-256 regardless. DigiCert emits `signing-certificate-v2` and needs no relaxation.

## 3. Independent validation

`scripts/validate-seal.sh` (committed, and run by the `validation` CI job) validates every
artifact in `tests/Fixtures/validation/`. The recorded output is
`tests/Fixtures/validation/pyhanko-output.txt`.

Two trust modes, named per artifact in the manifest so nothing is inferred from a filename:

- `fixture-only` — `--trust-replace --trust tests/Fixtures/crypto/root.test.crt`. The OS
  trust store is discarded, so only the fixture root counts. This is the strict mode.
- `fixture-plus-system` — `--trust …root.test.crt` with the OS store kept, which is what
  anchors a public timestamp authority's certificate.

Result of the recorded run, all eight as required:

Each artifact's required outcome is matched against pyHanko's **stated verdict**, not its exit
status. pyHanko exits non-zero for an invalid signature, for a file it cannot parse, and for an
environment error such as an unreadable `--trust` path alike, so an exit-status test would let
a broken invocation satisfy every negative expectation. Three outcomes are distinguished:
`valid` requires `judged VALID`, `invalid` requires `judged INVALID`, and `unreadable` requires
`Failed to read PDF file`.

| Artifact | Required | pyHanko |
|---|---|---|
| `sealed-b-b.pdf` | valid | judged VALID |
| `sealed-b-t.pdf` | valid | judged VALID |
| `sealed-b-t-untrusted-tsa.pdf` | invalid | judged INVALID (TSA untrusted) |
| `negative-modified-content.pdf` | invalid | judged INVALID |
| `negative-byte-range-overclaim.pdf` | invalid | judged INVALID ("does not cover the entire file") |
| `negative-truncated.pdf` | **unreadable** | Failed to read PDF file: EOF marker not found |
| `negative-incremental-update.pdf` | invalid | judged INVALID |
| `negative-forged-cms.pdf` | invalid | judged INVALID |
| `negative-untrusted-signer.pdf` | invalid | judged INVALID (no path to trust anchor) |

`negative-truncated.pdf` is labelled `unreadable` deliberately. Truncation takes the trailer
with the tail, so pyHanko never opens the file and its refusal says nothing about the byte
range. That refusal is real and worth pinning, but the coverage property needs a file a
validator can actually parse — which is what `negative-byte-range-overclaim.pdf` is: the
document is left intact and only the `/ByteRange` final length is inflated, at the same file
length, so nothing but the coverage rule can reject it.

### pyHanko's stated limitation

pyHanko's own documentation warns that its ordinary validation **is not a complete
structural PAdES-profile conformance check**. A VALID verdict above means: the CMS verifies
over the byte-ranged content, the signer's certificate chains to a configured anchor, and
the signature covers the file. It does *not* establish that the artifact satisfies every
clause of ETSI EN 319 142-1 V1.2.1 — for instance which attributes are required, forbidden,
or must be absent at each baseline level.

That gap is why the `pades-profile` job exists. The level claimed in section 2 rests on a
cryptographic and trust check from pyHanko **and** a profile verdict from DSS, which is a
different tool answering a different question; see below and
[`pades-profile.md`](pades-profile.md).

### DSS: now run, in its own job

Issue #7 also asks for European Commission DSS, the tool that gives a profile-level verdict.
When this document was first written it was deliberately out of scope, on the grounds that the
artifacts were committed, synthetic and small, so a DSS pass could be added later **against
exactly these bytes** without resealing anything. That is what happened, literally: the
`pades-profile` CI job runs `scripts/validate-pades-profile.sh`, which reads the committed
bytes in `tests/Fixtures/validation/` and never reseals. It now also reads a candidate set
sealed by the change under test: CI's `seal-candidates` job seals once and publishes the bytes
with a SHA-256 manifest, and the `validation` (pyHanko) and `pades-profile` (DSS) jobs each
verify every digest and then validate those same bytes. A green DSS result is therefore a
statement about what the candidate sealer emits, not only about what was committed earlier.

**DSS 6.5 reports `PAdES_BASELINE_B` for the B-B artifacts and `PAdES_BASELINE_T` for the B-T
artifacts.** The level claim in section 2 is now backed by a profile verdict and not only by
soundness plus the library's documented implementation.

The JVM stays out of the runtime. `tools/` is excluded by `.dockerignore` and is not in the
release bundle's file list; DSS is fetched from Maven Central by a CI job and discarded with
the runner. It is a separate job from `validation` so that a JVM or Maven Central problem
cannot mask a pyHanko regression.

Full findings, every warning DSS raised even on artifacts it passed, the two edits to its
validation policy and what its stock policy reports instead, and the one artifact on which the
two validators deliberately disagree: [`pades-profile.md`](pades-profile.md).

## 4. Fail-closed behaviour, and the test for each

Every case throws a typed subclass of
`App\Domain\Evidence\Sealing\Exceptions\SealingException`. No case returns a lower level, an
unsigned passthrough, or partially sealed bytes.

| Condition | Exception | Test |
|---|---|---|
| No certificate or key configured | `SealMaterialUnavailableException` | `SealMaterialTest::test_it_rejects_an_unconfigured_deployment` |
| Configured path missing or unreadable | `SealMaterialUnavailableException` | `SealMaterialTest::test_it_rejects_a_configured_path_that_does_not_exist` |
| No key id configured | `SealMaterialUnavailableException` | `SealMaterialTest::test_it_rejects_material_without_a_key_id` |
| Certificate not readable PEM X.509 | `SealMaterialInvalidException` | `SealMaterialTest::test_it_rejects_an_unreadable_certificate` |
| Certificate expired (or not yet valid) | `SealMaterialInvalidException` | `SealMaterialTest::test_it_rejects_an_expired_certificate` |
| Key does not match the certificate | `SealMaterialInvalidException` | `SealMaterialTest::test_it_rejects_a_private_key_that_does_not_match_the_certificate` |
| Wrong private-key passphrase | `SealMaterialInvalidException` | `SealMaterialTest::test_it_rejects_a_wrong_passphrase` |
| Digest algorithm outside sha256/384/512 | `SealMaterialInvalidException` | `SealMaterialTest::test_it_rejects_an_unsupported_digest_algorithm` |
| B-T requested, no TSA configured | `TimestampAuthorityNotConfiguredException` | `TcLibPdfSealerTest::test_it_refuses_b_t_when_no_timestamp_authority_is_configured` |
| B-T requested, TSA URL fails the destination policy | `TimestampAuthorityDestinationException` | `TcLibPdfSealerTest::test_it_refuses_b_t_when_the_configured_authority_fails_the_destination_policy`, `HttpTimestampAuthorityTest` (10 cases) |
| TSA unreachable or answering with a non-DER body | `TimestampAuthorityUnreachableException` | `PadesTimestampTest::test_an_unreachable_authority_fails_closed_rather_than_downgrading` |
| TSA response refused: empty, not a response, `rejection` status, trailing bytes, a token over other bytes, another request's nonce, an altered signature, an expired TSA certificate | `TimestampTokenRejectedException`, no artifact | `TimestampResponseRejectionTest`, offline and never skipped: `tests/Support/FakeTimestampAuthority` mints genuine tokens with `openssl ts` and the synthetic `tsa.test.crt`, and corrupts one thing per case; the good token is asserted to reach B-T first. The checks are tc-lib-pdf-sign's; a non-critical EKU and a policy mismatch stay covered by its own suite, since `openssl ts` will not mint the first and no request here names a policy (issue #1) |
| Empty or non-PDF input | `SealFailedException` | `TcLibPdfSealerTest::test_it_refuses_an_empty_input`, `…_an_input_that_is_not_a_pdf` |
| Artifact read back below the requested level | `SealFailedException` | `TcLibPdfSealerTest::test_it_refuses_to_return_an_artifact_that_does_not_reach_the_requested_level` |
| Artifact signed by a certificate other than the configured material | `SealFailedException` | `TcLibPdfSealerTest::test_it_refuses_an_artifact_signed_by_material_other_than_the_configured_one` |

### Tamper detection on the produced artifact

`SealedArtifactTamperingTest` starts from a genuinely sealed PDF and breaks exactly one
thing per case, so a pass cannot come from the file being unreadable for an unrelated
reason. The same artifacts go to pyHanko.

| Case | Detected by |
|---|---|
| Page geometry changed inside the signed range, same file length | CMS message digest |
| Tail truncated | `/ByteRange` over-claims the file, and the digest |
| Unexpected incremental revision appended | `/ByteRange` no longer covers the file |
| CMS of another sealed document spliced into `/Contents` | CMS message digest |
| Sealed with a key outside the trusted root | trust path, not integrity — the CMS verifies |

### SSRF policy on the TSA request

The TSA URL is operator configuration that a queue worker dereferences, so without a policy
it is an SSRF primitive. `HttpTimestampAuthority` refuses, before any packet leaves the
process: a scheme other than HTTP(S); plaintext HTTP unless `ESIGN_TSA_ALLOW_PLAINTEXT_HTTP`
is set; credentials in the URL; and any host where *any* A or AAAA answer is loopback,
RFC 1918, link-local, or otherwise reserved. It then pins the connection to the addresses it
validated (`CURLOPT_RESOLVE`), so a second DNS answer cannot move the target, and never
follows a redirect, because only the first hop was checked.

The rules themselves now live in `App\Domain\Delivery\Outbound\DestinationPolicy` (issue
#34), because webhook delivery needs exactly the same ones against a URL a tenant supplies;
`HttpTimestampAuthority` is the RFC 3161 transport and the TSA-specific wording of the
refusals. Everything described in this section is unchanged by that move, and
`HttpTimestampAuthorityTest` still pins it through the transport.

PHP's own `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE` is not sufficient on its
own, which was worth measuring rather than assuming. It covers RFC 1918, loopback,
link-local, IPv6 unique-local, and IPv4-mapped IPv6, and lets through:

| Range | What it is | Why it matters |
|---|---|---|
| `100.64.0.0/10` | RFC 6598 carrier-grade NAT | the space a shared host's internal network typically sits in |
| `192.0.0.0/24` | RFC 6890 IETF protocol assignments | not the public internet |
| `192.88.99.0/24` | RFC 7526 6to4 relay anycast | reaches a relay, not a host |
| `198.18.0.0/15` | RFC 2544 benchmarking | not the public internet |
| `64:ff9b::/96`, `64:ff9b:1::/48` | RFC 6052/8215 NAT64 | **carries an embedded IPv4 address** |
| `2002::/16` | RFC 3056 6to4 | **carries an embedded IPv4 address** |
| `2001::/32` | RFC 4380 Teredo | tunnelled, endpoint not the named address |
| `100::/64` | RFC 6666 discard-only | black hole |

The last four are the interesting ones: a v6 literal can name a v4 destination the v4 checks
would have refused. Measured, not assumed — before these prefixes were listed,
`http://[64:ff9b::7f00:1]/` (NAT64-mapped `127.0.0.1`) and `http://[2002:7f00:1::1]/`
(6to4-encapsulated `127.0.0.1`) both passed the entire policy. All eight are refused whole,
since a timestamp authority is never inside any of them, and
`HttpTimestampAuthorityTest` pins each refusal plus eight addresses immediately outside the
prefixes so the list cannot over-reach.

One residual, documented rather than fixed: an AAAA lookup that *fails* (SERVFAIL, timeout, a
resolver refusing the query type) is indistinguishable from "no AAAA record" through
`dns_get_record()` (now behind `App\Domain\Delivery\Outbound\SystemHostResolver`), and is
treated as the latter — refusing on it would make sealing fail on
any network whose resolver filters AAAA. The connection is pinned with `CURLOPT_RESOLVE` to
the addresses that were checked, so an unvalidated record cannot be reached even if one
existed.

tc-lib-pdf's own transport validates the URL's *shape* only. The policy is applied by
overriding the library's documented `postTimestampRequest()` transport seam
(`SealingDocument`), so the destination check cannot be bypassed by using the library
directly.

## 5. Notable findings from the prototype

**tc-lib-pdf signs a document it lays out; there is no incremental-update signing of foreign
bytes.** The sealer therefore imports the input's pages as Form XObjects into a new document
and signs that. Rendered appearance is preserved; the low-level byte representation is not.
Consequences, both consistent with the retention rule in `AGENTS.md`:

- the retained original is never rewritten — the sealed artifact is a new object under a new
  key, and `TcLibPdfSealerTest::test_it_leaves_the_input_bytes_untouched` pins that;
- an already-signed input cannot be counter-sealed while preserving its existing signature.
  The library's own import documentation states that signatures in a source file are not
  preserved as valid signatures in the output. Imported executed PDFs must therefore stay
  byte-preserved and unsealed, which is what the migration rule already requires.

**The engine's file allowlist is empty by default.** `tc-lib-file` rejects every local path
until one is allowlisted, so passing `file:///path/to/key.pem` to the signature
configuration fails with *"Unable to read the extra certificates file"*. Key material is
therefore read by `SealMaterial` and passed in as PEM strings. This is the better
arrangement anyway: reading, validating, and decrypting the key stays in application code,
the passphrase never travels further into the pipeline, and the engine gets no filesystem
access.

**Core-font metrics are not shipped.** tc-lib-pdf resolves even the standard-14 fonts
through a generated `<font>.json` metrics file, and the Composer dist package contains none
— they are a `make fonts` build artifact requiring the library's own `util/` toolchain.
Sealing does not depend on page content, so the synthetic fixtures are vector graphics with
no text. **This blocks nothing in Stage 0 but must be resolved before any text is rendered
into a PDF** (assembly, signature appearance, completion report). It is a packaging question
for the Preparation module, not a sealing one.

*Resolved for Stage 3* (issue #28) by `App\Domain\Preparation\TcPdf\CoreFontMetrics` and
`resources/fonts/courier.json`. Courier is fixed pitch — every glyph advances 600/1000 em —
so the committed metrics file states one property of the face rather than a transcribed
table, and the produced PDF carries only the standard `/BaseFont /Courier` declaration with
no embedded font program. Helvetica and Times remain unavailable for the same reason they
always were: their widths can only be transcribed, not derived.

**A validator's document-modification analysis is not a substitute for the byte-range rule.**
An earlier version of the incremental-update fixture appended a revision containing one
unreferenced object. pyHanko classed it as *"All modifications relate to signature
maintenance … compatible with the current document modification policy"* and judged the
signature **VALID**, even while reporting that the signature did not cover the entire file.
Only after the fixture was changed to redefine the page object did pyHanko judge it invalid.
The application's own rule — an artifact whose `/ByteRange` does not cover the whole file is
refused, full stop — is therefore stricter than the validator's default judgment, and is
what the publication gate uses.

**`__debugInfo()` is not containment for a secret.** Symfony's VarDumper — which is what
`dd()`, `dump()`, and an exception page's stack-frame locals use — *merges* `__debugInfo()`
with the reflected property set rather than replacing it, so it descends into the underlying
property anyway; `serialize()` and `var_export()` ignore the method outright. Measured on the
first version of `SealMaterial`: `print_r()` and `var_dump()` were clean, while `dd()`,
`serialize()`, and `var_export()` each wrote the unencrypted private key out in full. The key
now lives inside a `\SensitiveParameterValue`, which redacts under all of those and refuses to
serialize at all, and `SealMaterialTest` pins every vector separately. Worth recording because
the redaction *looked* right and a review that only read the docblock would have passed it.

**An exit status is not a verdict.** pyHanko exits non-zero for an invalid signature, for a
file it cannot parse, and for an environment error such as an unreadable `--trust` path — all
alike. The first version of `scripts/validate-seal.sh` treated any non-zero exit as
"invalid", which meant `negative-truncated.pdf` "passed" on a parse error without pyHanko ever
reading its signature, and a mistyped trust path would have satisfied every negative
expectation at once. Outcomes are now matched against the printed verdict, and the truncation
fixture is labelled for what it actually demonstrates.

**A trailing zero byte in a signature is not padding.** The reserved `/Contents` field is
fixed-size and zero-padded, and trimming trailing `0` characters to find the CMS corrupts
any signature whose last byte is `0x00`. That produced an intermittent failure in roughly
one seal in a few hundred. `TcLibPdfArtifactValidator` now takes the CMS by its own DER
length instead. Recorded because the mistake is easy to repeat and its symptom looks like
flaky crypto.

## 6. Open gaps

1. **~~No profile-level conformance check.~~ Closed 2026-09-08.** DSS 6.5 now runs over the
   committed artifacts in the `pades-profile` CI job and reports `PAdES_BASELINE_B` and
   `PAdES_BASELINE_T` as claimed; see [`pades-profile.md`](pades-profile.md). What remains open
   is narrower and is listed there: an explicit normative requirement matrix clause by clause
   was **not** produced, and a level verdict from a conformant validator is not the same thing
   as one.
2. **B-LT and B-LTA are unbuilt.** The library supports them, but they need a CA-issued seal
   certificate with a reachable OCSP responder or CRL distribution point, plus ongoing
   preservation operations (periodic archive timestamps, revocation refresh). They are not
   booleans to flip, and must not be presented as such.
3. **Key custody is unaddressed.** Stage 0 uses a committed throwaway fixture key. Real
   operation needs: material outside the repository, image layers, and document storage;
   mounted only into the worker role in Docker; expiry monitoring against
   `SealMaterial::$notAfter`; a rotation procedure that preserves verification of old
   artifacts by key id; and a compromise response. A single-account shared host cannot
   isolate the key from application PHP, and the deployment documentation has to say so.
   *Since addressed:* [`docs/operations/seal-key-management.md`](../operations/seal-key-management.md)
   covers custody, expiry monitoring, `esign:seal:rotate` with verification by key id, and
   compromise response; the Docker layout mounts the key into the worker alone, and the web role
   sends on the worker's seal readiness attestation (issue #37).
4. **No CA-issued certificate.** Per
   [`ADR 0003`](../adr/0003-seal-material-and-timestamp-authority.md) the first release
   seals with a self-issued certificate. Artifacts are cryptographically verifiable, and
   viewers will not show a trusted seal until an operator installs a CA-issued one. This is
   a documented product limitation, not a defect.
5. **TSA choice is an unresolved trade-off.** No public authority tried offers both HTTPS
   and a widely trusted root. The current default is HTTPS-only, which means an operator
   wanting a trusted timestamp must opt into plaintext HTTP for the timestamp request. The
   token is signed and nonce-matched either way; what leaks over plaintext is the document
   digest.
6. **Signing time is not evidence of time.** The `/M` entry and the CMS signing time are the
   sealing host's clock. Only the RFC 3161 token attests a time independently, and only as
   far as the authority is trusted. Signer acceptance time, sealing time, and timestamp time
   remain three distinct facts in the evidence model.
7. **No revocation checking in validation.** `scripts/validate-seal.sh` passes
   `--no-revocation-check`, because a self-issued fixture chain publishes no responder. Once
   the chain is CA-issued, that flag must go.

## 7. Reproducing this

```bash
# Regenerate the synthetic key material (throwaway; see tests/Fixtures/crypto/README.md)
tests/Fixtures/crypto/generate.sh

# Backend gate, including every fail-closed and tamper case
./vendor/bin/pint --test
composer test

# Reseal the artifacts and validate them independently
scripts/validate-seal.sh --regenerate

# Ask DSS what profile the committed artifacts actually reach (needs a JDK 17+ and Maven)
scripts/validate-pades-profile.sh

# What CI does: seal one candidate set, verify its digests, hand the same bytes to both
scripts/seal-candidates.sh generate /tmp/seal-candidates
scripts/seal-candidates.sh verify /tmp/seal-candidates
scripts/validate-seal.sh --dir /tmp/seal-candidates
scripts/validate-pades-profile.sh --dir /tmp/seal-candidates --out /tmp/dss-candidates
```

On every change under the backend or docker filters, the `seal-candidates` CI job runs
`scripts/seal-candidates.sh generate`, and the `validation` and `pades-profile` jobs download
that one artifact set, run `scripts/seal-candidates.sh verify` against the digest the producing
job published, and validate it (`pades-profile` also re-checks the committed specimens). When no timestamp authority answers, the B-T rows stay in the manifest and the script
reports them as `SKIPPED`, counts them in its own tally (`Checked N; M skipped`), and emits a
`::warning::` plus a job-summary note. Listing them either way is the point: an artifact simply
absent from the manifest would drop out of the tally silently, which is exactly how a run with
no B-T evidence would come to look like a B-T pass. A run that is supposed to have egress can
set `ESIGN_REQUIRE_ALL_ARTIFACTS=1` to turn a skip into a failure; CI deliberately does not,
so a TSA outage is tolerated but never silent.

An artifact that is missing *without* being recorded as skipped is a hard failure, so
forgetting to regenerate the fixtures cannot pass either.

# Finalization capacity

What finalizing an envelope costs in memory and time at the limits the application admits, on
each deployment profile, and what that means for the limits you configure (issue #280).

Finalization is the slowest and largest thing the application does: after the last signature it
assembles the executed document (the whole set, plus one per set member), seals each, validates
each, writes the evidence and reads every artifact back from storage
([`docs/evidence/finalization.md`](../evidence/finalization.md)). It runs in the queue worker, so
its limits are the worker's: PHP's `memory_limit`, the job's timeout and, in Docker, the
container's memory.

**Read this first:** every number here was measured on one shared, contended development machine,
not on production hardware (see [The machine and the margin](#the-machine-and-the-margin)). The
memory numbers are properties of the code and the documents and transfer well between machines;
the times do not, and are given as ranges with a margin applied.

## In short

- **cPanel (1G cron line)** finalizes every workload the issue names that the set ceilings admit,
  up to 100 MiB and 20 documents, in 10–22 seconds. Image-heavy sets at 100 MiB peak at 839–841
  MiB, over the 800 MiB headroom target; give the worker **1280M** for headroom.
- **Docker as shipped now (the worker alone at 1280M, issue #297)** finalizes every named workload
  the set ceilings admit, up to 100 MiB, 20 documents and 1,500 pages, with headroom: 841 MiB at
  most for 500 pages; a 1,500-page set of 94 MiB peaks at 1,028 MiB, over the 1,000 MiB headroom
  target but inside the limit. See [The Docker worker at 1280M](#the-docker-worker-at-1280m-issue-297).
- **Docker before #297 (512M for every role)** finalized single documents at the per-document
  ceilings with headroom, but **not document sets above about 50 MiB**: every 100 MiB boundary
  set ran the worker out of memory while sealing. The `docker` rows in the tables below the 1280M
  section are those measurements.
- **Pages in a set are bounded at admission** (issue #298): 1,500 by default, the most the
  Docker worker finalized at 512M, configurable with `ESIGN_DOCUMENTS_MAX_SET_PAGES`. Without it
  no profile finalized 4,000 pages; from 8,000 the envelope ended `finalization_failed`, below
  that the worker ran out of memory. Follow-up 2, now fixed.
- **Time is not the constraint** once the job carries its own 600-second timeout (fixed here; the
  cPanel worker was killing finalizations at 60 seconds), and documents reach the read child
  without a quadratic copy (fixed here). The slowest completed case took 41 seconds.
- An **out-of-memory finalization is no longer retried forever** (issue #299). After
  `ESIGN_FINALIZATION_MAX_ABANDONED_ATTEMPTS` (default 3) attempts in a row end without a result,
  the resume sweep moves the envelope to `finalization_failed`, where the owners are alerted.
  Follow-up 3, now fixed.

## What is admitted

These are the ceilings a document and a document set pass before an envelope can be sent, and so
the largest work finalization can be handed. All but the set page limit predate the measurements
below; that one was set from them (issue #298).

| Limit | Value | Where |
|---|---|---|
| One document | 32 MiB (33,554,432 bytes) | `ESIGN_DOCUMENTS_MAX_BYTES`, `config/esign.php` → `documents.max_bytes` |
| Pages in one document | 500 | `ESIGN_DOCUMENTS_MAX_PAGES` → `documents.max_pages` |
| Objects in one document | 100,000 | `ESIGN_DOCUMENTS_MAX_OBJECTS` → `documents.max_objects` |
| Documents in a set | 20 | `DocumentSet::MAX_DOCUMENTS` |
| Bytes in a set | 100 MiB (104,857,600 bytes) | `DocumentSet::MAX_TOTAL_BYTES` |
| Pages in a set | 1,500 | `ESIGN_DOCUMENTS_MAX_SET_PAGES` → `documents.max_set_pages` (at least 1) |
| Memory for one document read | 256 MiB | `ESIGN_DOCUMENTS_PREFLIGHT_MEMORY_BUDGET_BYTES` → `documents.preflight_memory_budget_bytes`; it also bounds reading back an assembled output |

**Why 1,500 pages.** It is the largest set the Docker worker as then shipped (512M) finalized in the
[pages ladder](#pages-in-a-set): `3x500x2.5-image`, 1,500 pages, 411 MiB of PHP memory at the peak
(454 MiB for the process tree) in 13.5 seconds, inside the hard limits though not inside the
400 MiB headroom target. 2,000 pages ran it out of memory. The cPanel profile (1G) finalized
3,000 pages (900 MiB, no headroom) and not 4,000, so a deployment whose worker has 1G can raise the
limit to about 3,000; nothing measured finalizes more. Before this limit a set could reach
20 × 500 = 10,000 pages and fail only after everyone had signed.

The limit counts every member's pages, and a single document is a set of one. It is checked when
an envelope is created, when a draft's set gains pages and when a template version takes a set,
so a sender is refused before anyone is invited
([`docs/preparation/document-sets.md`](../preparation/document-sets.md#limits)). It is not checked
again after that: an envelope sent before the limit was lowered still finalizes. It bounds pages
only; a 1,500-page set of large image-heavy documents is still bounded by bytes. The Docker worker
at 1280M (follow-up 1, issue #297) finalizes the largest measured, 94 MiB, at 1,028 MiB.

## Reproducing the measurements

One command, from a checkout with `composer install` done:

```bash
php scripts/finalization-capacity.php                       # every named workload, docker + cpanel
php scripts/finalization-capacity.php --workload=count-text --profile=cpanel --samples=3
php scripts/finalization-capacity.php --workload=4x125x12.5-image --profile=docker --repeat=3 --no-export
```

| Option | Meaning |
|---|---|
| `--workload=<name or spec>` | A named workload (below) or a spec `<documents>x<pages each>x<MiB each>-<image\|text>`: `4x125x25-image` is four 125-page documents of just under 25 MiB each. Fractions are allowed (`4x125x12.5-image`). Repeatable. Default: every named workload. |
| `--profile=<name>` | `docker`, `cpanel` or `cpanel-in-process` (below). Repeatable. Default: `docker` and `cpanel`. |
| `--samples=<n>` | Fresh-process runs per case, for a timing range. Default 1. |
| `--repeat=<n>` | Envelopes finalized one after another in the same process, to see what a long-lived worker retains. Default 1. |
| `--no-export` | Skip the evidence export after finalization. |
| `--job-timeout=<seconds>` | Replace the profile's job timeout, for a deployment with a different one. |
| `--out=<dir>` | Where `results.json`, `results.csv` and one log per case go. Default: a new temporary directory. |

It prints one line per case as it finishes and a Markdown summary at the end, and exits 0 only
when every admitted case completed within its profile's hard limits. Under the default set page
limit, workloads above 1,500 pages (the `pages` workload and most of the pages ladder) are now
`admission_refused`; to measure them, run with the limit raised, for example
`ESIGN_DOCUMENTS_MAX_SET_PAGES=10000 php scripts/finalization-capacity.php --workload=pages`. The
runner passes its environment to every case. The same runner is the
manual-only [`capacity.yml`](../../.github/workflows/capacity.yml) workflow, which uploads the
results; it is never part of the pull-request gate (`docs/operations/ci.md`). The gate runs
`tests/Feature/Evidence/FinalizationCapacityHarnessTest.php` instead, which takes the same harness
and runner through a whole case at a few hundred kilobytes.

### What one case does

Each case is a fresh PHP process (`vendor/bin/phpunit tests/Capacity/FinalizationCapacityTest.php`
under the profile's `-d memory_limit`), so no case inherits another's memory. Inside it,
`tests/Support/Capacity/FinalizationCapacityHarness.php`:

1. **Generates** the workload's PDFs with `SyntheticCapacityPdf`: deterministic from a seed, every
   byte real page content that assembly keeps (no padding, nothing mocked). The `image` variant
   draws one incompressible noise image per page; the `text` variant writes Courier prose plus
   text in embedded synthetic TrueType fonts (one font per ten pages, unique glyphs per document),
   with uncompressed content streams. Each document has a visible label with its seed and page.
2. **Admits** them the way a sender's upload is admitted: `DocumentIntake` with the real preflight
   under the configured limits, then the real envelope factory with the real set ceilings. A
   refusal is recorded as `admission_refused`, not bypassed. The manifest records each document's
   seed, generated and admitted bytes, pages and SHA-256.
3. **Signs** a two-signer envelope (fields on the first page and on the set's last page) through
   the real state machine, at B-B with the synthetic test seal key.
4. **Finalizes** by running the queued `FinalizeEnvelope` job, with the real assembler, sealer,
   validator and artifact store (local disk in a private working directory). Pass-through
   decorators on those four ports time each call and record PHP's peak memory for each stage;
   the peak counter is reset when the job starts, so generation and admission are not counted.
5. **Verifies** the envelope completed, exactly one completion was published, the artifacts are
   the expected ones (evidence, completion report, combined executed document, one per member for
   a set) with matching digests, every sealed artifact validates, and the inputs are unchanged.
6. **Exports** the evidence bundle (unless `--no-export`), as the download does.

The runner watches from outside: it samples the resident memory of the whole process tree
(including document-read child processes) and the working directory's size every 100 ms,
attributes them to the phase the harness reports, and kills the tree if a finalization job runs
past the profile's job timeout. With `--repeat`, each job gets its own deadline, as a worker
gives it; the batch is still reported as a whole (`phases.finalize`) beside each job (`jobs`). A case that ran out of memory, timed out or was killed is reported
as such, with the log, never as a missing row.

### Profiles

| Profile | `memory_limit` | Document reads | Job timeout | Headroom target |
|---|---|---|---|---|
| `docker` | 1280M (the worker role's `-d memory_limit`, `ESIGN_WORKER_MEMORY_LIMIT` in `.docker/scripts/entrypoint.sh`; 512M before #297) | child process (`ESIGN_DOCUMENTS_ISOLATION=process` in the image) | 600 s (`--timeout=600`) | 1,000 MiB PHP allocated (400 MiB at 512M) |
| `cpanel` | 1G (the documented cron lines) | child process | 600 s (`FinalizeEnvelope::$timeout`; it was 60 s before, see below) | 800 MiB |
| `cpanel-in-process` | 1G | in the worker itself (a host that cannot start a child) | 600 s | 800 MiB |

*Hard limits* is the issue's compatibility bar: the case completed under the `memory_limit` and
inside the job timeout. *Headroom* is the issue's proposed operating budget: PHP's allocated peak
at most 400 MiB (Docker) or 800 MiB (cPanel), and finalization inside 80% of the job timeout.

### Named workloads

| Name | Spec | Shape |
|---|---|---|
| `control` | 2 fixtures | The existing two-document, four-page set |
| `single-image`, `single-text` | `1x500x32-*` | One document just under 32 MiB, 500 pages |
| `aggregate-image`, `aggregate-text` | `4x125x25-*` | Four documents, 125 pages each, just under 100 MiB in all |
| `count-image`, `count-text` | `20x25x5-*` | Twenty documents, 25 pages each, just under 100 MiB in all |
| `pages` | `20x500x5-image` | Twenty documents of 500 pages: 10,000 pages, just under 100 MiB |

The generator aims just under each target: the boundary sets were admitted at 99.2–99.8 MiB
(the 10,000-page `pages` set at 94.3 MiB, because 500-page documents carry more per-page
overhead), single documents at 31.4–31.8 MiB. The committed results record each document's exact
bytes and hash.

## The machine and the margin

| | |
|---|---|
| CPU | 4 vCPUs, Intel Xeon @ 2.30 GHz, shared with other work during the runs |
| Memory | 15.7 GiB, no container or cgroup limit (so the process-tree figures are the whole footprint) |
| OS, PHP | Linux 6.18 x86_64, PHP 8.5.13 CLI with pcntl and `proc_open` |
| Code | commit `b02dc7d` for the main, ladder and repeated-job runs; `e9a848f` (which only adds the failure record) for the page-count runs from 1,000 pages up and the `pages` rerun |
| Storage, database | local disk; SQLite in memory |
| Seal | B-B, offline, the synthetic test key; no timestamp authority |

**Memory** is a property of the code, the PHP version and the documents, not of the machine: three
fresh-process samples of every case agreed to the MiB. It is reported as PHP's allocated peak
(`memory_get_peak_usage(true)`, what `memory_limit` is checked against) and as the peak resident
memory of the whole process tree, which includes document-read child processes. The margin applied
to memory is the issue's operating headroom: a profile has headroom when its peak is at most
1,000 MiB of 1,280 (Docker; 400 MiB of 512 before #297) or 800 MiB of 1 GiB (cPanel), about 78%
of the limit.

**Time** depends on the machine and on what else it is doing. Timings are the range over three
fresh processes; the stage tables are the first. The margin applied to time: assume production
finalizes up to **three times slower** than this machine (slower shared-hosting CPUs, contention),
and require that to fit in 80% of the job timeout (480 of 600 seconds). The slowest completed case
here took 41 seconds, so the time budget holds with a factor of about 11 to spare; at the named
ceilings (at most 22 seconds) the factor is above 20.

## Results

`Finalize s` is the queued job, from dispatch to return; for a case that did not complete, it is
the time until it failed. `Hard limits` is "completed under the `memory_limit` and inside the job
timeout"; `Headroom` is the profile's PHP budget (1,000 MiB for Docker at 1280M, 400 at 512M,
800 for cPanel) and 80% of the timeout. The raw results, with every document's seed, size and
SHA-256, the per-stage figures and the machine record, are in
[`capacity/finalization-2026-12.json`](capacity/finalization-2026-12.json) and
[`.csv`](capacity/finalization-2026-12.csv) for the runs before #297, and in the files the next
section names for the Docker worker at 1280M.

### The Docker worker at 1280M (issue #297)

The decision on #297 gives the Docker worker role alone a 1280M PHP limit, in a container capped
at 1.5 GiB; the web and scheduler roles keep 512M. The `docker` profile now measures that.
Results: [`capacity/finalization-2026-12-docker-1280m.json`](capacity/finalization-2026-12-docker-1280m.json)
and [`.csv`](capacity/finalization-2026-12-docker-1280m.csv), from two runs of
`php scripts/finalization-capacity.php --profile=docker` on the same machine as below, at commit
`bd0a9d7` with only the harness profile changed. Another test suite shared the CPUs for part of
the run, so these times are higher than the 512M ones; the memory figures are unaffected (every
sample of a case agreed to the MiB, and with the 512M runs, within 2 MiB, wherever both
completed).

Every named workload, three fresh processes each (`--samples=3`):

| Workload | Outcome | Docs | Pages | Set MiB | Finalize s (min / median / max) | PHP peak allocated MiB | Process tree peak RSS MiB | Hard limits | Headroom |
|---|---|---:|---:|---:|---|---:|---:|---|---|
| `control` | completed | 2 | 4 | 0.0 | 0.6 / 0.6 / 0.6 | 85 | 188 | yes | yes |
| `single-image` | completed | 1 | 500 | 31.4 | 3.5 / 3.5 / 3.6 | 332 | 396 | yes | yes |
| `single-text` | completed | 1 | 500 | 31.8 | 5.0 / 5.2 / 5.3 | 269 | 361 | yes | yes |
| `aggregate-image` | completed | 4 | 500 | 99.2 | 11.6 / 11.7 / 12.0 | 841 | 878 | yes | yes |
| `aggregate-text` | completed | 4 | 500 | 99.8 | 27.6 / 27.8 / 29.2 | 558 | 643 | yes | yes |
| `count-image` | completed | 20 | 500 | 99.2 | 14.3 / 14.3 / 15.1 | 841 | 870 | yes | yes |
| `count-text` | completed | 20 | 500 | 99.7 | 29.3 / 29.8 / 30.2 | 559 | 658 | yes | yes |
| `pages` (before the page limit) | finalization failed | 20 | 10,000 | 94.3 | 13.9 / 14.1 / 16.6 | – | 1277 | **no** | – |

That run, before the set page limit, exits 1, because of `pages` alone: as on every profile,
reading back the 10,000-page combined output exceeds the 256 MiB per-read budget and the envelope
moves to `finalization_failed`. Memory is not the cause, so no worker limit fixes it. The page
limit per set at admission (#298, follow-up 2) turns it into a refusal before invitations, which
the harness records as `admission_refused` and counts as within limits. Run again with that limit
merged (one sample, results in
[`capacity/finalization-2026-12-docker-1280m-page-limit.json`](capacity/finalization-2026-12-docker-1280m-page-limit.json)
and [`.csv`](capacity/finalization-2026-12-docker-1280m-page-limit.csv)), every other named
workload peaks within 1 MiB of the table above (841 MiB at most), `pages` is refused at admission
("A document set has at most 1500 pages in all, and this one has 10000"), and
`php scripts/finalization-capacity.php --profile=docker` **exits 0**.

The sets the 1,500-page limit still admits, one sample each:

| Workload | Outcome | Docs | Pages | Set MiB | Finalize s | PHP peak allocated MiB | Process tree peak RSS MiB | Hard limits | Headroom |
|---|---|---:|---:|---:|---:|---:|---:|---|---|
| `3x500x2.5-image` | completed | 3 | 1,500 | 6.4 | 25.3 | 413 | 456 | yes | yes |
| `3x500x32-image` | completed | 3 | 1,500 | 94.3 | 29.6 | 1028 | 1054 | yes | **no** |
| `3x500x32-text` | completed | 3 | 1,500 | 95.5 | 36.1 | 793 | 811 | yes | yes |

That run exits 0. The worst of them, 1,500 image-heavy pages at 94 MiB, peaks at 1,028 MiB: 80%
of 1280M, so it completes, but above the 1,000 MiB headroom target. The process tree, which a
container limit counts, peaked at 1,054 MiB, inside the 1.5 GiB container with room for `/tmp`.

### Before #297: the issue's workloads, three fresh processes each

Every `docker` row from here to the end of [A long-lived worker](#a-long-lived-worker) was
measured at the earlier 512M limit, and says what that limit did.

| Workload | Profile | Outcome | Docs | Pages | Set MiB | Finalize s (min / median / max) | PHP peak allocated MiB | Process tree peak RSS MiB | Hard limits | Headroom |
|---|---|---|---:|---:|---:|---|---:|---:|---|---|
| `control` | docker | completed | 2 | 4 | 0.0 | 0.4 / 0.4 / 0.4 | 85 | 188 | yes | yes |
| `control` | cpanel | completed | 2 | 4 | 0.0 | 0.4 / 0.4 / 0.4 | 85 | 188 | yes | yes |
| `control` | cpanel-in-process | completed | 2 | 4 | 0.0 | 0.1 / 0.1 / 0.1 | 85 | 127 | yes | yes |
| `single-image` | docker | completed | 1 | 500 | 31.4 | 2.5 / 2.5 / 2.6 | 332 | 413 | yes | yes |
| `single-image` | cpanel | completed | 1 | 500 | 31.4 | 2.6 / 2.6 / 2.7 | 332 | 385 | yes | yes |
| `single-image` | cpanel-in-process | completed | 1 | 500 | 31.4 | 2.2 / 2.2 / 2.4 | 352 | 385 | yes | yes |
| `single-text` | docker | completed | 1 | 500 | 31.8 | 3.6 / 3.7 / 3.8 | 271 | 358 | yes | yes |
| `single-text` | cpanel | completed | 1 | 500 | 31.8 | 3.7 / 3.7 / 3.7 | 271 | 360 | yes | yes |
| `single-text` | cpanel-in-process | completed | 1 | 500 | 31.8 | 3.4 / 3.4 / 3.5 | 283 | 313 | yes | yes |
| `aggregate-image` | docker | out of memory | 4 | 500 | 99.2 | 5.1 / 5.4 / 5.5 | – | 787 | **no** | – |
| `aggregate-image` | cpanel | completed | 4 | 500 | 99.2 | 9.7 / 9.8 / 9.8 | 839 | 865 | yes | no |
| `aggregate-image` | cpanel-in-process | completed | 4 | 500 | 99.2 | 7.0 / 7.0 / 7.7 | 929 | 947 | yes | no |
| `aggregate-text` | docker | out of memory | 4 | 500 | 99.8 | 17.6 / 18.1 / 18.2 | – | 644 | **no** | – |
| `aggregate-text` | cpanel | completed | 4 | 500 | 99.8 | 19.1 / 19.4 / 19.8 | 556 | 646 | yes | yes |
| `aggregate-text` | cpanel-in-process | completed | 4 | 500 | 99.8 | 17.9 / 18.1 / 18.2 | 638 | 635 | yes | yes |
| `count-image` | docker | out of memory | 20 | 500 | 99.2 | 7.0 / 7.0 / 7.2 | – | 799 | **no** | – |
| `count-image` | cpanel | completed | 20 | 500 | 99.2 | 10.2 / 10.2 / 10.7 | 841 | 881 | yes | no |
| `count-image` | cpanel-in-process | completed | 20 | 500 | 99.2 | 7.0 / 7.2 / 7.7 | 929 | 928 | yes | no |
| `count-text` | docker | out of memory | 20 | 500 | 99.7 | 19.2 / 19.3 / 19.3 | – | 649 | **no** | – |
| `count-text` | cpanel | completed | 20 | 500 | 99.7 | 21.0 / 21.1 / 22.4 | 559 | 642 | yes | yes |
| `count-text` | cpanel-in-process | completed | 20 | 500 | 99.7 | 17.7 / 17.8 / 17.8 | 643 | 689 | yes | yes |
| `pages` | docker | finalization failed | 20 | 10,000 | 94.3 | 9.7 / 9.9 / 9.9 | – | 1273 | **no** | – |
| `pages` | cpanel | finalization failed | 20 | 10,000 | 94.3 | 9.2 / 9.7 / 9.9 | – | 1273 | **no** | – |
| `pages` | cpanel-in-process | out of memory | 20 | 10,000 | 94.3 | 8.8 / 9.0 / 9.3 | – | 1070 | **no** | – |

Every completed case was verified: the envelope `completed` with exactly one completion event, the
expected artifacts (evidence, completion report, combined executed document, and one executed
document per member for a set) stored, read back and matching their digests, every sealed
artifact validating, and the inputs unchanged.

Where the time and the memory go, at the cPanel profile (first sample; seconds, and PHP's
allocated peak in MiB during the stage). `validate` counts the sealer's own validation of its
output as well as finalization's, so it runs twice per seal. The export is the evidence bundle
built after finalization, as a download builds it; its temporary space is in the last column, on
top of the stored artifacts.

| Workload | Assemble: calls, s, peak | Seal: calls, s, peak | Validate: calls, s | Store: calls, s | Finalize s | Export: s, archive MiB | Working directory peak MiB: finalize / export |
|---|---|---|---|---|---:|---|---|
| `control` | 3, 0.3, 85 | 3, 0.0, 85 | 6, 0.0 | 5, 0.0 | 0.4 | 0.0, 0 | 0 / – |
| `single-image` | 1, 1.0, 185 | 1, 1.4, 332 | 2, 0.1 | 3, 0.0 | 2.6 | 1.9, 94 | 99 / 287 |
| `single-text` | 1, 2.4, 161 | 1, 1.2, 269 | 2, 0.1 | 3, 0.0 | 3.7 | 4.8, 43 | 64 / 216 |
| `aggregate-image` | 5, 4.8, 411 | 5, 4.0, 839 | 10, 0.8 | 7, 0.3 | 9.8 | 7.9, 397 | 353 / 1198 |
| `aggregate-text` | 5, 16.1, 360 | 5, 2.4, 556 | 10, 0.3 | 7, 0.1 | 19.1 | 16.9, 190 | 310 / 810 |
| `count-image` | 21, 5.7, 391 | 21, 3.5, 841 | 42, 0.6 | 23, 0.3 | 10.2 | 8.0, 397 | 387 / 1197 |
| `count-text` | 21, 17.8, 339 | 21, 2.5, 559 | 42, 0.4 | 23, 0.1 | 21.0 | 16.8, 189 | 310 / 809 |

### Between the ceilings: the Docker profile

Two samples each, Docker profile, to find where 512 MiB runs out. Image-heavy sets cost the most
memory per byte: their content does not compress, so every copy finalization holds is full size.

| Workload | Profile | Outcome | Docs | Pages | Set MiB | Finalize s (min / median / max) | PHP peak allocated MiB | Process tree peak RSS MiB | Hard limits | Headroom |
|---|---|---|---:|---:|---:|---|---:|---:|---|---|
| `1x500x16-image` | docker | completed | 1 | 500 | 15.7 | 2.0 / 2.0 / 2.0 | 238 | 306 | yes | yes |
| `1x500x24-image` | docker | completed | 1 | 500 | 23.8 | 2.3 / 2.3 / 2.3 | 288 | 350 | yes | yes |
| `4x125x6.25-image` | docker | completed | 4 | 500 | 24.5 | 4.2 / 4.2 / 4.2 | 317 | 360 | yes | yes |
| `4x125x9.375-image` | docker | completed | 4 | 500 | 36.9 | 4.8 / 5.0 / 5.0 | 403 | 415 | yes | no |
| `4x125x12.5-image` | docker | completed | 4 | 500 | 49.4 | 5.7 / 5.8 / 5.8 | 492 | 493 | yes | no |
| `4x125x18.75-image` | docker | out of memory | 4 | 500 | ≈ 74 | 4.0 / 4.1 / 4.1 | – | 627 | **no** | – |
| `4x125x12.5-text` | docker | completed | 4 | 500 | 49.8 | 10.2 / 10.2 / 10.2 | 359 | 437 | yes | yes |
| `20x25x1.25-image` | docker | completed | 20 | 500 | 24.5 | 5.6 / 5.7 / 5.7 | 319 | 372 | yes | yes |
| `20x25x2.5-image` | docker | completed | 20 | 500 | 49.4 | 6.9 / 7.1 / 7.1 | 492 | 523 | yes | no |
| `20x25x2.5-text` | docker | completed | 20 | 500 | 49.7 | 11.5 / 11.6 / 11.6 | 362 | 440 | yes | yes |

### Pages in a set

One sample each. The set ceilings bound bytes and documents but not pages, and memory grows with
pages much faster than with bytes: 2,000 pages totalling 8.6 MiB need more memory (714 MiB) than
a 100 MiB text-heavy set of 500 pages (556 MiB). Set sizes marked ≈ are estimated from the same
generator's completed documents, because the run died before it reported them.

| Workload | Profile | Outcome | Docs | Pages | Set MiB | Finalize s (min / median / max) | PHP peak allocated MiB | Process tree peak RSS MiB | Hard limits | Headroom |
|---|---|---|---:|---:|---:|---|---:|---:|---|---|
| `2x500x12.5-image` | docker | completed | 2 | 1,000 | 24.1 | 9.0 | 418 | 442 | yes | no |
| `2x500x2.5-image` | cpanel | completed | 2 | 1,000 | 4.3 | 7.6 | 276 | 289 | yes | yes |
| `2x500x2.5-image` | docker | completed | 2 | 1,000 | 4.3 | 7.6 | 278 | 290 | yes | yes |
| `3x500x2.5-image` | docker | completed | 3 | 1,500 | 6.4 | 13.5 | 411 | 454 | yes | no |
| `4x500x2.5-image` | cpanel | completed | 4 | 2,000 | 8.6 | 21.2 | 714 | 674 | yes | yes |
| `4x500x2.5-image` | docker | out of memory | 4 | 2,000 | 8.6 | 15.9 | – | 471 | **no** | – |
| `6x500x2.5-image` | cpanel | completed | 6 | 3,000 | 12.9 | 41.0 | 900 | 943 | yes | no |
| `6x500x2.5-image` | docker | out of memory | 6 | 3,000 | 12.9 | 27.0 | – | 552 | **no** | – |
| `8x500x2.5-image` | cpanel | out of memory | 8 | 4,000 | ≈ 17 | 52.9 | – | 816 | **no** | – |
| `8x500x2.5-image` | docker | out of memory | 8 | 4,000 | ≈ 17 | 16.6 | – | 565 | **no** | – |
| `12x500x2.5-image` | cpanel | out of memory | 12 | 6,000 | ≈ 26 | 67.5 | – | 1064 | **no** | – |
| `12x500x2.5-image` | docker | out of memory | 12 | 6,000 | ≈ 26 | 14.8 | – | 767 | **no** | – |
| `16x500x2.5-image` | cpanel | finalization failed | 16 | 8,000 | 34.4 | 7.4 | 165 | 864 | **no** | – |
| `16x500x2.5-image` | docker | finalization failed | 16 | 8,000 | 34.4 | 7.5 | 165 | 865 | **no** | – |
| `20x500x2.5-image` | cpanel | finalization failed | 20 | 10,000 | ≈ 43 | 8.6 | – | 967 | **no** | – |
| `20x500x2.5-image` | docker | finalization failed | 20 | 10,000 | ≈ 43 | 8.6 | – | 967 | **no** | – |
| `pages` | cpanel | finalization failed | 20 | 10,000 | 94.3 | 9.8 | 325 | 1273 | **no** | – |
| `pages` | docker | finalization failed | 20 | 10,000 | 94.3 | 9.4 | 325 | 1273 | **no** | – |

### A long-lived worker

Three envelopes finalized one after another in one process (`--repeat=3 --no-export`). PHP keeps
about 75–160 MiB more allocated after the first job than before it, then stays flat: no growth
from job to job, and later jobs take as long as the first.

| Workload | Profile | Allocated before job 1 → after jobs 1, 2, 3 (MiB) | Finalize s, jobs 1 / 2 / 3 |
|---|---|---|---|
| `single-image` | docker | 87 → 161, 163, 163 | 2.5 / 2.5 / 2.5 |
| `4x125x6.25-image` | docker | 71 → 155, 159, 159 | 4.1 / 4.1 / 4.0 |
| `aggregate-image` | cpanel | 71 → 229, 233, 233 | 8.6 / 8.7 / 9.1 |

Both profiles' workers already recycle on that: `queue:work`'s `--memory` (default 128 MB; the
cPanel worker passes `ESIGN_QUEUE_MEMORY`, default 128) stops the worker after a job that leaves
it above the threshold, and the next worker starts clean (Docker's restart policy, the next cron
tick).

### What the figures say

- **Memory follows what finalization holds at once**, and the peak is always the in-process seal
  of the largest output (the combined document of a set). The sealer re-imports the whole
  document to write it out signed, which costs about three times the document, on top of the
  review bytes, the combined output and every per-member output that `EnvelopeFinalizer` keeps
  until it publishes. For image-heavy sets of 500 pages that is about 7 MiB of PHP memory per MiB
  of documents, over a baseline of about 85 MiB (25 MiB → 317, 50 MiB → 492, 100 MiB → 839).
  Text-heavy sets of the same size need about two thirds of that.
- **Pages cost more than bytes.** At 1,000 pages a set needs 276–418 MiB whatever its size;
  2,000 pages need 714 MiB at 8.6 MiB, 3,000 pages 900 MiB at 12.9 MiB.
- **Isolation saves memory in the worker** (about 90 MiB at the ceilings, because the assembler's
  work happens in the child), but the child's resident memory is still the host's: for a 100 MiB
  set the process tree peaks at 865–881 MiB with isolation and 928–947 MiB without.
- **Time** at the named ceilings is 10–22 seconds, most of it assembly for text-heavy documents
  (font programs and many small content streams) and sealing for image-heavy ones. The pages
  ladder is slower (41 seconds for 3,000 pages), still far inside 600 seconds.
- **The export** is not part of finalization and runs in the web process in production; here it
  needed 8–17 seconds and about twice the archive in temporary space at the ceilings (a 397 MiB
  archive, 810 MiB of staging), matching
  [`deploy-docker.md`](deploy-docker.md#evidence-export-memory-and-temporary-space). Its PHP peak
  stayed under 235 MiB; nothing about finalization's memory follows from the export's.

## Fixed by these measurements

Three problems the first runs found were small enough to fix with the harness; each has a test
that fails without its fix.

- **cPanel finalizations were killed at 60 seconds.** `esign:queue:work-bounded` runs
  `queue:work` without `--timeout`, so wherever pcntl is loaded every job got the framework's
  default of 60 seconds. Before the next fix, the `count-text` set took 56–60 seconds on this
  profile and one of three runs was killed at 60; a killed finalization stays `finalizing`, and
  the resume sweep sends it back into the same timeout every ten minutes. `FinalizeEnvelope` now
  carries `$timeout = 600`, the Docker worker's value, in its payload
  (`tests/Feature/Evidence/FinalizeEnvelopeTimeoutTest.php`).
- **Handing documents to a child process was quadratic.** The process library keeps a string
  input as one buffer and copies what is left after every pipe-sized write: about 40 seconds of
  the worker's CPU to hand a 100 MiB set to the assembly child, more than the assembly itself.
  `ChildProcessDocumentReader` now hands the request over in 1 MiB chunks. At the ceilings on the
  cPanel profile, `count-image` went from 23–47 seconds to 10 and `count-text` from 56–60 to 21,
  and the `pages` failure below is reached in 10 seconds instead of 43
  (`ProcessIsolationTest::test_the_request_is_handed_to_the_child_in_bounded_chunks`).
- **`max_execution_time` was shared by every job a worker ran.** PHP counts it once per process,
  and on Linux it is CPU time. The shipped image's php.ini sets 300 seconds for every SAPI,
  including the worker, which runs for an hour; whichever job crossed the worker's 300th CPU
  second died, whatever its own size, and was left for the resume sweep. A `JobProcessing`
  listener now restarts the limit for each job, so it is the per-job backstop php.ini says it is
  (`tests/Feature/Delivery/Queue/RestartExecutionTimeLimitTest.php`).

## Supported limits, and what each profile needs

| | Docker as shipped (worker 1280M, since #297) | cPanel (1G cron line) |
|---|---|---|
| Single documents at the per-document ceilings (32 MiB, 500 pages) | **supported**, with headroom (332 MiB) | **supported**, with headroom |
| Sets of up to 500 pages in all | **supported to the 100 MiB and 20-document ceilings**, with headroom: 841 MiB (image-heavy), 558–559 MiB (text-heavy) | **supported to the 100 MiB and 20-document ceilings**: 839–841 MiB (image-heavy, over the 800 MiB headroom target), 556–559 MiB (text-heavy) |
| Pages in a set | **1,500, the default admission limit, at up to 94 MiB**: 1,028 MiB image-heavy (no headroom), 793 MiB text-heavy. More pages were not measured at 1280M (at 1G, 3,000 completed at 900 MiB and 4,000 ran out of memory); measure before raising the limit | **up to about 3,000** (900 MiB, no headroom); 4,000 runs out of memory. Raise the limit to 3,000 at most |
| Sets of 8,000 pages or more | refused at admission by the page limit; with the limit raised that far, refused at finalization (`finalization_failed`, below) | the same |
| Time | at most 41 s against 600 s | the same; 600 s now applies |

What finalizing everything the set ceilings admit up to about 3,000 pages needs, with the
headroom margin:

- **PHP `memory_limit` in the worker: 1280M** (the measured 841–929 MiB peak at 500 pages is
  66–73% of it; a 1,500-page set of 94 MiB reached 1,028 MiB, 80%). 1G completes every measured
  case up to 3,000 pages but without headroom, and is what the cPanel cron lines already set. The
  worker is the only process that needs it; the web role does not finalize.
- **Worker host or container memory: at least 1.5 GiB**, for the PHP peak plus the document-read
  child (process-tree peaks of 865–947 MiB at the 100 MiB ceiling, 943 MiB at 3,000 pages with
  1 GiB, and 1,054 MiB for the 1,500-page set at 1280M), with room for `/tmp`, which is a tmpfs
  in the example and is charged to the same limit.
- **Job timeout: 600 seconds**, as now on both profiles. The slowest measured case needs 41.
- **Temporary space for the export: about twice the archive**, 800 MiB at the ceilings, in the
  web process's temporary directory, as `deploy-docker.md` already says.

Docker ships with that since #297: the entrypoint runs the worker role's `queue:work` with
`-d memory_limit=1280M` (`ESIGN_WORKER_MEMORY_LIMIT` changes it), and
`docker-compose.prod.example.yml` caps `esign-worker` at 1.5 GiB. The web and scheduler roles keep
`.docker/php/php.ini`'s 512M. Both are ceilings, not reservations: a worker that is not sealing a
large set uses far less. `WorkerMemoryLimitTest` keeps the entrypoint, the example and this
harness's `docker` profile at the same limit. A deployment that raises
`ESIGN_DOCUMENTS_MAX_SET_PAGES` above 1,500 should measure its worker at the new limit first.

## Not supported yet: follow-ups

Each of these is an admitted workload that does not complete; none is fixed here, because each
needs a decision the issue reserves for a reviewed follow-up (deployment resources, an admission
bound enforced before invitations, or less allocation).

1. **Fixed (issue #297): the shipped Docker profile now finalizes the sets the ceilings admit.**
   At 512M every 100 MiB boundary set, and any set above about 50 MiB (image-heavy), ran the
   worker out of memory during the seal. The worker role alone now runs with 1280M in a 1.5 GiB
   container ([The Docker worker at 1280M](#the-docker-worker-at-1280m-issue-297)); sets above
   1,500 pages are refused at admission (item 2). Allocating less (hand the sealer's re-import to
   a child process as assembly already is, seal by incremental update instead of re-importing, or
   let `EnvelopeFinalizer` release the review bytes and each unsealed output as soon as it is
   sealed) remains a possible later improvement; it would bring the 1,500-page, 94 MiB set back
   under the headroom target.
2. **Fixed (issue #298): pages in a set are bounded at admission**, to 1,500 by default
   (`ESIGN_DOCUMENTS_MAX_SET_PAGES`, at least 1), the most the Docker worker finalized at 512M; see
   [What is admitted](#what-is-admitted). A set over it is refused before anyone is invited. What
   it prevents, as measured without it: no profile finalizes 4,000 pages. 4,000 and
   6,000 pages run a 1G worker out of memory; 8,000 and more fail cleanly, because reading back
   the combined output exceeds the 256 MiB per-read memory budget (`Page geometry could not be
   read: Inspecting this PDF needed more than the 268435456 bytes...`) and the envelope moves to
   `finalization_failed`. Both happened after everyone had signed.
   Raising the read-back budget alone does not help: tried, the same 10,000-page set then ran a
   1G worker out of memory in the sealer instead, which is the worse failure (next item).
3. **Fixed (issue #299): running out of memory now ends in a terminal state.** An out-of-memory
   fatal is a crash, not a failure: the run is left unfinished and the envelope stays
   `finalizing`, and the resume sweep used to dispatch it again every ten minutes into the same
   exhaustion, indefinitely. The sweep now counts attempts in a row that ended without a result
   and, after `esign.finalization.max_abandoned_attempts` of them
   (`ESIGN_FINALIZATION_MAX_ABANDONED_ATTEMPTS`, default 3), moves the envelope to
   `finalization_failed` through the ordinary failure transition, with a reason starting
   `attempts_exhausted`: the owners are alerted, the webhook and audit events are the usual
   ones, and nothing is dispatched again until an operator retries. An attempt still inside the
   resume window or the job's 600-second timeout is never counted
   ([`docs/evidence/finalization.md`](../evidence/finalization.md), "Attempts that never
   finish"). What remains is the cause, on a worker given less than the memory above or a page
   limit raised past what the worker finalizes: the envelope still cannot finalize there, and the
   retry needs it.
4. **The database queue's `retry_after` (90 s) is shorter than the job timeout (600 s).** With
   more than one worker on the same queue, a finalization still running after 90 seconds is
   handed to a second worker, which records it as failed (`tries = 1`) without touching the
   envelope. Harmless to the envelope, noisy in `failed_jobs`. Both profiles as documented run one
   worker. Set `DB_QUEUE_RETRY_AFTER` above 600 if you run more.

## Not measured

- **B-T** (a timestamp authority round trip per seal): adds latency per seal, not memory; the
  harness can be pointed at a controlled responder, but these runs used B-B.
- **Remote storage** (S3 and compatibles): `store` here is local disk, under a second per case.
  Remote storage adds the upload and read-back of about 205 MiB of artifacts at the ceilings.
- **A memory cgroup**: no container limit here, so figures are PHP's counters and the process
  tree's resident memory. In a container, the tmpfs at `/tmp` and page cache count too.
- **Real hosts**: a real cPanel account (CloudLinux LVE limits count the whole process tree), a
  Docker host, MySQL instead of in-memory SQLite, and concurrency: one worker, one job at a time.
- **Normalization** (`ESIGN_DOCUMENTS_NORMALIZE_REBUILD_PAGES`, off by default) rebuilds pages at
  intake; the stored revisions it produces were not measured.
- **Shapes between the measured points**, and other content (scanned pages, JPEG/JPX images,
  forms, many fonts per page). The two generator variants are the extremes of compressibility,
  not of every structure a real PDF has.

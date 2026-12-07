#!/usr/bin/env bash
#
# Profile-level PAdES conformance check with European Commission DSS.
#
# This is the second, independent half of the seal evidence, and it exists because pyHanko's
# own documentation states that its ordinary validation is NOT a complete structural
# PAdES-profile conformance check. scripts/validate-seal.sh (pyHanko) establishes that the CMS
# verifies over the byte-ranged content, that the signer chains to a configured anchor, and
# that the signature covers the file. It does not establish which ETSI EN 319 142-1 baseline
# the artifact satisfies. DSS derives exactly that from the signature's structure and reports
# it as a SignatureLevel, so a signature that were merely a valid PKCS#7 rather than a
# conformant baseline signature would read PKCS7_B or PDF_NOT_ETSI instead of PAdES_BASELINE_B.
#
# Deliberately kept separate from scripts/validate-seal.sh and from the `validation` CI job:
# a DSS or JVM infrastructure problem must not be able to mask a pyHanko regression, or the
# reverse.
#
# Which bytes it reads:
#   * By default, the committed specimens under tests/Fixtures/validation/ exactly as they are,
#     which is what docs/stage0/sealing.md promised a later DSS pass would do. They are a
#     regression corpus: a DSS or policy change that moved a verdict on known bytes shows here.
#   * With --dir DIR, a candidate set sealed by the change under test. CI's `seal-candidates`
#     job seals once (scripts/seal-candidates.sh generate) and publishes the bytes with a
#     SHA-256 manifest; this job and the pyHanko job each verify every digest
#     (scripts/seal-candidates.sh verify) and then validate those exact bytes. That is what
#     makes a green DSS result a statement about what this change's sealer emits. The
#     expectations still come from the committed pades-profile-manifest.tsv in this checkout,
#     never from the candidate directory.
#
# What it does NOT do:
#   * It never reseals. Sealing belongs to scripts/seal-candidates.sh (and, for the committed
#     specimens, to `scripts/validate-seal.sh --regenerate`).
#   * It trusts only the anchor the manifest names for that row, and nothing else — no OS
#     store, no EU trusted list, no online CRL or OCSP fetch. The run is fully offline after
#     the Maven dependencies are resolved, so its verdicts do not depend on the runner's
#     egress. An artifact may appear under more than one trust mode; that is how the seal-key
#     rotation rows show the two anchors actually discriminate.
#   * It says nothing about timestamp-authority trust; that is pyHanko's half of the evidence.
#
# Nothing here is part of the application. The repository's runtime is PHP only; this Java tool
# is CI-only, is excluded from the production image by .dockerignore, and is not in the release
# bundle's file list in scripts/build-release.sh. See the "CI-only tooling" section of
# THIRD_PARTY_NOTICES.md for its licences.
#
# Usage:
#   scripts/validate-pades-profile.sh              # build the tool if needed, then validate
#   scripts/validate-pades-profile.sh --rebuild    # force a clean rebuild of the tool first
#   scripts/validate-pades-profile.sh --dir DIR --out OUT
#       validate the candidate artifacts in DIR; write dss-output.txt, dss-report.json and
#       DSS's XML reports under OUT instead of next to the committed specimens
#
# A B-T artifact that is absent from DIR because no timestamp authority answered when it was
# sealed (it is named in DIR/b-t-skipped.txt, as scripts/validate-seal.sh also reads) is
# reported as SKIPPED with a warning, not passed over and not failed.
# ESIGN_REQUIRE_ALL_ARTIFACTS=1 turns a skip into a failure, as in scripts/validate-seal.sh.
#
# Environment:
#   MAVEN_ARGS   extra arguments for the Maven build (CI passes --batch-mode -o where useful)
#
# Exit status: 0 when every artifact reported exactly the level, conclusion and timestamp
# outcome the manifest requires.
set -euo pipefail

caller_dir="$PWD"
repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$repo_root"

absolute() {
    case "$1" in
        /*) printf '%s' "$1" ;;
        *) printf '%s' "$caller_dir/$1" ;;
    esac
}

# The expectations are always the committed ones; only the artifact bytes can come from elsewhere.
manifest='tests/Fixtures/validation/pades-profile-manifest.tsv'
validation_dir='tests/Fixtures/validation'
tool_dir='tools/dss'
policy="$tool_dir/validation-policy.xml"
jar="$tool_dir/target/pades-profile-check.jar"
report_dir="$tool_dir/reports"
json_output="$validation_dir/dss-report.json"
output_file="$validation_dir/dss-output.txt"
artifact_source='the committed specimens'

rebuild=0
candidate_dir=''
out_dir=''
while [ "$#" -gt 0 ]; do
    case "$1" in
        --rebuild) rebuild=1 ;;
        --dir|--out)
            [ -n "${2:-}" ] || { echo "error: $1 needs a directory." >&2; exit 2; }
            if [ "$1" = '--dir' ]; then
                candidate_dir="$(absolute "$2")"
            else
                out_dir="$(absolute "$2")"
            fi
            shift
            ;;
        *) echo "error: unknown argument '$1'." >&2; exit 2 ;;
    esac
    shift
done

if [ -n "$candidate_dir" ]; then
    if [ ! -d "$candidate_dir" ]; then
        echo "error: $candidate_dir is not a directory." >&2
        exit 1
    fi
    if [ -z "$out_dir" ]; then
        # Never write the candidate run's reports over the committed corpus's.
        echo 'error: --dir needs --out, so the candidate reports do not overwrite the committed ones.' >&2
        exit 2
    fi
    validation_dir="$candidate_dir"
    artifact_source='a candidate set sealed by the change under test'
fi
if [ -n "$out_dir" ]; then
    mkdir -p "$out_dir"
    report_dir="$out_dir/reports"
    json_output="$out_dir/dss-report.json"
    output_file="$out_dir/dss-output.txt"
fi
skipped_list="$validation_dir/b-t-skipped.txt"

# A file the fixture writer recorded as skipped because no timestamp authority answered.
recorded_as_skipped() {
    [ -f "$skipped_list" ] && grep -qF "$1:" "$skipped_list"
}

# Trust modes, named per row in the manifest so nothing is inferred from a filename. The names
# match scripts/validate-seal.sh's, minus fixture-plus-system: this check is never given an OS
# trust store, so it makes no claim about a public timestamp authority.
trust_fixture_only='tests/Fixtures/crypto/root.test.crt'
trust_rotation_target_only='tests/Fixtures/crypto/root-b.test.crt'

trust_anchor_for() {
    case "$1" in
        fixture-only) printf '%s' "$trust_fixture_only" ;;
        rotation-target-only) printf '%s' "$trust_rotation_target_only" ;;
        *) return 1 ;;
    esac
}

for required in "$manifest" "$trust_fixture_only" "$trust_rotation_target_only" "$policy" "$tool_dir/pom.xml"; do
    if [ ! -f "$required" ]; then
        echo "error: $required is missing." >&2
        exit 1
    fi
done

# --- resolve the tool --------------------------------------------------------
# Java and Maven are provided by the CI job (actions/setup-java, which also caches ~/.m2).
# Locally, install a JDK 17+ and Maven; there is no vendored wrapper, because a checked-in
# wrapper jar is one more binary in a repository whose whole point is auditable artifacts.
if ! command -v java >/dev/null 2>&1; then
    echo 'error: no `java` on PATH. This check needs a JDK 17 or newer.' >&2
    echo '       CI provides one via actions/setup-java; locally install any JDK 17+.' >&2
    exit 1
fi

if ! command -v mvn >/dev/null 2>&1; then
    echo 'error: no `mvn` on PATH. The DSS jars are resolved from Maven Central.' >&2
    exit 1
fi

if [ "$rebuild" -eq 1 ] || [ ! -f "$jar" ]; then
    echo "Building $jar"
    # shellcheck disable=SC2086 # MAVEN_ARGS is a deliberate word-split argument list.
    (cd "$tool_dir" && mvn ${MAVEN_ARGS:-} -q package)
fi

if [ ! -f "$jar" ]; then
    echo "error: the Maven build did not produce $jar." >&2
    exit 1
fi

# --- run DSS ----------------------------------------------------------------
rm -rf "$report_dir"
mkdir -p "$report_dir"

# The artifact list comes from the manifest, not from a glob, so a fixture that exists on disk
# but is not accounted for cannot ride along unchecked, and one that is listed but absent is a
# hard failure rather than a silently shorter run. Rows are bucketed by trust mode, because DSS
# takes one trust configuration per run and an artifact may be listed under two of them.
modes=()
while IFS=$'\t' read -r file trust level conclusion timestamps note; do
    case "$file" in
        ''|'#'*) continue ;;
    esac
    if [ -z "$trust" ] || [ -z "$level" ] || [ -z "$conclusion" ] || [ -z "$timestamps" ]; then
        echo "error: malformed manifest row for '$file' (expected 6 tab-separated columns)." >&2
        exit 1
    fi
    if ! trust_anchor_for "$trust" >/dev/null; then
        echo "error: unknown trust mode '$trust' for '$file' in $manifest." >&2
        exit 1
    fi
    if [ ! -f "$validation_dir/$file" ]; then
        if recorded_as_skipped "$file"; then
            continue
        fi
        echo "error: $validation_dir/$file is listed in $manifest but not present." >&2
        echo '       Regenerate the artifacts (scripts/seal-candidates.sh, or' >&2
        echo '       scripts/validate-seal.sh --regenerate for the committed set), or fix the manifest.' >&2
        exit 1
    fi
    case " ${modes[*]-} " in
        *" $trust "*) ;;
        *) modes+=("$trust") ;;
    esac
done < "$manifest"

if [ "${#modes[@]}" -eq 0 ]; then
    echo "error: $manifest lists no artifacts." >&2
    exit 1
fi

summary_dir="$(mktemp -d)"
trap 'rm -rf "$summary_dir"' EXIT

# One DSS run per trust mode. Reports go to a per-mode subdirectory because the same artifact
# is validated twice under different anchors and the two XML reports must not overwrite
# each other.
for mode in "${modes[@]}"; do
    mode_artifacts=()
    while IFS=$'\t' read -r file trust level conclusion timestamps note; do
        case "$file" in
            ''|'#'*) continue ;;
        esac
        [ "$trust" = "$mode" ] || continue
        [ -f "$validation_dir/$file" ] || continue
        case " ${mode_artifacts[*]-} " in
            *" $validation_dir/$file "*) ;;
            *) mode_artifacts+=("$validation_dir/$file") ;;
        esac
    done < "$manifest"

    mkdir -p "$report_dir/$mode"
    java -jar "$jar" \
        --trust "$(trust_anchor_for "$mode")" \
        --policy "$policy" \
        --json "$report_dir/$mode.json" \
        --report-dir "$report_dir/$mode" \
        "${mode_artifacts[@]}" > "$summary_dir/$mode.tsv"
done

# One committed JSON report covering every run, so a reader does not have to reassemble it
# from the CI artifact.
{
    printf '{\n  "runs": [\n'
    first=1
    for mode in "${modes[@]}"; do
        [ "$first" -eq 1 ] || printf ',\n'
        first=0
        printf '  { "trustMode": "%s", "report":\n' "$mode"
        cat "$report_dir/$mode.json"
        printf '  }'
    done
    printf '\n  ]\n}\n'
} > "$json_output"

# --- compare against the manifest -------------------------------------------
: > "$output_file"

log() {
    printf '%s\n' "$1" | tee -a "$output_file"
}

dss_version="$(sed -n 's/.*"dssVersion": "\([^"]*\)".*/\1/p' "$json_output" | head -1)"
java_version="$(sed -n 's/.*"java": "\([^"]*\)".*/\1/p' "$json_output" | head -1)"

log "European Commission DSS $dss_version (dss-pades / dss-validation), Java $java_version"
log "policy: $policy (DSS stock policy with two marked edits; see the file header)"
for mode in "${modes[@]}"; do
    log "trust mode $mode: $(trust_anchor_for "$mode") — the only anchor, no OS store and no trusted list"
done
log "artifacts: $artifact_source, $validation_dir, read as they are and not resealed"
if [ -f "$validation_dir/provenance.txt" ]; then
    while IFS= read -r line; do
        log "  $line"
    done < "$validation_dir/provenance.txt"
fi
log "validated at: $(date -u '+%Y-%m-%dT%H:%M:%SZ')"
log ''

failures=0
checked=0
skipped=0

while IFS=$'\t' read -r file trust want_level want_conclusion want_timestamps note; do
    case "$file" in
        ''|'#'*) continue ;;
    esac

    if [ ! -f "$validation_dir/$file" ]; then
        # Only reachable for a file the writer recorded as skipped; anything else absent was
        # already a hard failure above.
        log "SKIPPED  $file ($trust) — no artifact was produced on the run that sealed this set"
        log "         $(grep -F "$file:" "$skipped_list" | head -1)"
        log ''
        skipped=$((skipped + 1))
        continue
    fi

    line="$(awk -F'\t' -v f="$file" '$1 == f { print; exit }' "$summary_dir/$trust.tsv")"
    if [ -z "$line" ]; then
        log "FAIL     $file ($trust) — DSS produced no result line for this artifact"
        failures=$((failures + 1))
        continue
    fi

    got_level="$(printf '%s' "$line" | cut -f2)"
    got_conclusion="$(printf '%s' "$line" | cut -f3)"
    got_timestamps="$(printf '%s' "$line" | cut -f4)"
    checked=$((checked + 1))

    mismatch=''
    [ "$got_level" = "$want_level" ] || mismatch="$mismatch level(want $want_level, got $got_level)"
    [ "$got_conclusion" = "$want_conclusion" ] || mismatch="$mismatch conclusion(want $want_conclusion, got $got_conclusion)"
    [ "$got_timestamps" = "$want_timestamps" ] || mismatch="$mismatch timestamps(want $want_timestamps, got $got_timestamps)"

    if [ -z "$mismatch" ]; then
        log "OK       $file ($trust) — $got_level, $got_conclusion, timestamps: $got_timestamps"
    else
        log "FAIL     $file ($trust) —$mismatch"
        failures=$((failures + 1))
    fi
    log "         $note"
    log ''
done < "$manifest"

# Every message DSS raised is copied into the recorded output, including on artifacts it
# accepted. A warning on a passing artifact is a finding, not noise, and
# docs/stage0/pades-profile.md lists them; suppressing them here would make that document
# unverifiable. The full structure — PDF revision facts, per-timestamp conclusions — stays in
# the JSON report beside this file.
log '--- messages DSS raised, per artifact (warnings on passing artifacts included) ---'
awk '
    /^  \{ "trustMode": / { sub(/, "report":$/, ""); sub(/^ +\{ "trustMode": /, ""); print ""; print "TRUST MODE " $0; next }
    /^      "file": / { sub(/,$/, ""); sub(/^ +"file": /, ""); print ""; print "  FILE " $0; next }
    /^          "(errors|warnings|info)": / { sub(/,$/, ""); sub(/^ +/, "    "); print; next }
    /^      "error": / { sub(/,$/, ""); sub(/^ +/, "    "); print; next }
' "$json_output" | tee -a "$output_file"
log ''

log "Checked $checked manifest row(s) across ${#modes[@]} trust mode(s); $skipped skipped; $failures did not report what the manifest requires."

if [ "$failures" -ne 0 ]; then
    echo "PAdES profile check failed. Full output in $output_file, JSON in $json_output," >&2
    echo "DSS's own XML reports in $report_dir." >&2
    exit 1
fi

if [ "$skipped" -ne 0 ]; then
    echo "::warning title=PAdES profile check incomplete::$skipped manifest row(s) had no artifact (no timestamp authority answered when $validation_dir was sealed)."
    if [ "${ESIGN_REQUIRE_ALL_ARTIFACTS:-0}" = '1' ]; then
        echo "ESIGN_REQUIRE_ALL_ARTIFACTS=1 and $skipped row(s) were skipped." >&2
        exit 1
    fi
fi

echo "PAdES profile check passed ($checked rows, ${#modes[@]} trust modes). Output in $output_file, JSON in $json_output."

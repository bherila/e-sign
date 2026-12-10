#!/usr/bin/env bash
#
# Seal one candidate set of validation artifacts with the code under test, and verify a copy of
# that set before a validator reads it.
#
# Why this exists: pyHanko (scripts/validate-seal.sh) and European Commission DSS
# (scripts/validate-pades-profile.sh) answer different questions about the same artifact. If
# each job sealed its own artifacts, or if one of them read only the committed specimens, a
# green DSS result would say nothing about what this change's sealer emits. CI therefore seals
# once, in the `seal-candidates` job, publishes the bytes with a SHA-256 manifest, and both
# validator jobs check every digest before reading a single byte. The committed specimens under
# tests/Fixtures/validation stay as an additional regression corpus (DSS still validates them).
#
# Usage:
#   scripts/seal-candidates.sh generate OUT_DIR
#       Reseal every artifact with the checked-out code into OUT_DIR (emptied first), write
#       provenance.txt and SHA256SUMS. Prints the SHA-256 of SHA256SUMS and, under GitHub
#       Actions, also exports it as the step output `sums-sha256`.
#
#   scripts/seal-candidates.sh verify DIR [EXPECTED_SHA256_OF_SHA256SUMS]
#       Fail unless SHA256SUMS in DIR matches the expected digest (when given), every listed
#       file is present with exactly that digest, and no file in DIR is unlisted.
#
# Exit status: 0 on success, non-zero with a reason on stderr otherwise.
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
sums_name='SHA256SUMS'

die() {
    echo "error: $*" >&2
    exit 1
}

usage() {
    sed -n '2,/^set -euo pipefail$/p' "${BASH_SOURCE[0]}" | sed '$d; s/^# \{0,1\}//' >&2
    exit 2
}

# The artifacts are written by a PHP test with fixed names; anything else in the directory is
# either a mistake or a substitution, and either way it is refused rather than listed.
safe_name() {
    [[ "$1" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]]
}

generate() {
    local out="${1:-}"
    [ -n "$out" ] || usage
    mkdir -p "$out"
    out="$(cd "$out" && pwd)"
    case "$out" in
        "$repo_root"|"$repo_root/tests/Fixtures/validation")
            die "refusing to write candidates over $out; give a scratch directory."
            ;;
    esac
    find "$out" -mindepth 1 -delete

    echo "Sealing candidate artifacts into $out with the checked-out code"
    (
        cd "$repo_root"
        ESIGN_WRITE_VALIDATION_FIXTURES=1 ESIGN_VALIDATION_FIXTURES_DIR="$out" \
            php artisan test --filter=ValidationFixturesTest
    )

    # The writer is skipped, not failed, without its environment variable. A skip here would
    # publish an empty set that verifies perfectly, so the essentials are required by name.
    local required
    for required in manifest.tsv sealed-b-b.pdf finalized-executed.pdf rotation-retired-key.pdf rotation-active-key.pdf; do
        [ -f "$out/$required" ] || die "the fixture writer did not produce $required in $out."
    done

    local commit
    commit="$(git -C "$repo_root" rev-parse HEAD 2>/dev/null || echo unknown)"
    {
        echo "commit: $commit"
        echo "generated_at: $(date -u '+%Y-%m-%dT%H:%M:%SZ')"
        echo "php: $(php -r 'echo PHP_VERSION;')"
        echo "openssl: $(openssl version | cut -d' ' -f1-2)"
        if [ -n "${GITHUB_RUN_ID:-}" ]; then
            echo "github_run: ${GITHUB_SERVER_URL:-https://github.com}/${GITHUB_REPOSITORY:-}/actions/runs/$GITHUB_RUN_ID (attempt ${GITHUB_RUN_ATTEMPT:-1})"
        fi
    } > "$out/provenance.txt"

    local name files=()
    while IFS= read -r name; do
        safe_name "$name" || die "unexpected file name '$name' in $out."
        files+=("$name")
    done < <(find "$out" -mindepth 1 -maxdepth 1 -printf '%f\n' | LC_ALL=C sort)

    if [ -n "$(find "$out" -mindepth 1 ! -type f -print -quit)" ]; then
        die "$out contains something other than regular files."
    fi

    local sums
    sums="$(cd "$out" && sha256sum -- "${files[@]}")"
    printf '%s\n' "$sums" > "$out/$sums_name"

    local digest
    digest="$(sha256sum "$out/$sums_name" | cut -c1-64)"

    echo "Wrote ${#files[@]} file(s) and $sums_name (sha256 $digest):"
    cat "$out/$sums_name"

    if [ -n "${GITHUB_OUTPUT:-}" ]; then
        echo "sums-sha256=$digest" >> "$GITHUB_OUTPUT"
    fi
    if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
        {
            echo '### Candidate sealed artifacts'
            echo
            echo "Sealed once by commit \`$commit\`. Both validators verify these digests before reading the bytes."
            echo
            echo "\`$sums_name\` sha256: \`$digest\`"
            echo
            echo '```'
            cat "$out/$sums_name"
            echo '```'
        } >> "$GITHUB_STEP_SUMMARY"
    fi
}

verify() {
    local dir="${1:-}" expected="${2:-}"
    [ -n "$dir" ] || usage
    [ -d "$dir" ] || die "$dir is not a directory."
    [ -f "$dir/$sums_name" ] || die "$dir has no $sums_name; these are not published candidate artifacts."

    # The manifest itself is bound to the job that produced it: CI passes that job's digest of
    # SHA256SUMS through a job output, so a manifest swapped together with the files it lists
    # is refused here rather than verifying against itself.
    if [ -n "$expected" ]; then
        [[ "$expected" =~ ^[0-9a-f]{64}$ ]] || die "the expected digest '$expected' is not a SHA-256."
        local actual
        actual="$(sha256sum "$dir/$sums_name" | cut -c1-64)"
        [ "$actual" = "$expected" ] || die "$sums_name has sha256 $actual, the producing job published $expected."
        echo "$sums_name matches the digest the producing job published ($expected)."
    elif [ "${ESIGN_REQUIRE_SUMS_DIGEST:-0}" = '1' ]; then
        die 'ESIGN_REQUIRE_SUMS_DIGEST=1 and no expected digest of the manifest was given.'
    fi

    local listed=() line name
    while IFS= read -r line; do
        [[ "$line" =~ ^[0-9a-f]{64}\ [\ *]([^/]+)$ ]] || die "malformed $sums_name line: $line"
        name="${BASH_REMATCH[1]}"
        safe_name "$name" || die "$sums_name lists an unexpected name '$name'."
        [ "$name" != "$sums_name" ] || die "$sums_name lists itself."
        listed+=("$name")
    done < "$dir/$sums_name"
    [ "${#listed[@]}" -gt 0 ] || die "$sums_name lists nothing."

    # Every byte a validator reads has to be the byte the producing job hashed.
    (cd "$dir" && sha256sum --check --strict --quiet -- "$sums_name") \
        || die "a candidate artifact in $dir does not match $sums_name."

    # And nothing may ride along unlisted: a validator globbing or reading by name must not be
    # able to pick up a file the producing job never hashed.
    local present
    present="$(find "$dir" -mindepth 1 -maxdepth 1 ! -name "$sums_name" -printf '%f\n' | LC_ALL=C sort)"
    local want
    want="$(printf '%s\n' "${listed[@]}" | LC_ALL=C sort)"
    if [ "$present" != "$want" ]; then
        echo "Present but unlisted, or listed but absent:" >&2
        diff <(printf '%s\n' "$want") <(printf '%s\n' "$present") >&2 || true
        die "the contents of $dir do not match $sums_name."
    fi
    if [ -n "$(find "$dir" -mindepth 1 ! -type f -print -quit)" ]; then
        die "$dir contains something other than regular files."
    fi

    echo "Verified ${#listed[@]} candidate file(s) in $dir against $sums_name."
    if [ -f "$dir/provenance.txt" ]; then
        sed 's/^/  /' "$dir/provenance.txt"
    fi
}

case "${1:-}" in
    generate) shift; generate "$@" ;;
    verify) shift; verify "$@" ;;
    *) usage ;;
esac

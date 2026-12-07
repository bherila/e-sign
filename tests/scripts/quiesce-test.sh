#!/usr/bin/env bash
# scripts/deploy/quiesce.sh against a fake /proc: an eSign Artisan process run by the PHP CLI,
# under its plain or versioned name, holds the deploy; other users', other applications' and
# non-PHP processes do not; malformed hook arguments are refused before anything is inspected.
set -euo pipefail

repository=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
script="$repository/scripts/deploy/quiesce.sh"
temporary=$(cd "$(mktemp -d)" && pwd -P)
trap 'rm -rf "$temporary"' EXIT

fail() {
    echo "FAIL: $*" >&2
    exit 1
}

home="$temporary/home"
stable="$home/e-sign-laravel"
candidate_path=.deployments/e-sign-laravel/releases/candidate
proc="$temporary/proc"
bin="$temporary/bin"
mkdir -p "$stable" "$home/$candidate_path" "$proc" "$bin" "$temporary/other-app"
touch "$stable/artisan" "$home/$candidate_path/artisan" "$temporary/other-app/artisan"
for executable in php php8.5 php-cgi bash; do
    printf '#!/bin/sh\n' >"$bin/$executable"
    chmod +x "$bin/$executable"
done

make_process() {
    local pid=$1 uid=$2 executable=$3 cwd=$4
    shift 4
    mkdir -p "$proc/$pid"
    printf 'Name:\tfixture\nUid:\t%s\t%s\t%s\t%s\n' "$uid" "$uid" "$uid" "$uid" >"$proc/$pid/status"
    ln -s "$bin/$executable" "$proc/$pid/exe"
    ln -s "$cwd" "$proc/$pid/cwd"
    printf '%s\0' "$@" >"$proc/$pid/cmdline"
}

quiesce() {
    HOME="$home" DEPLOY_QUIESCE_PROC_ROOT="$proc" DEPLOY_QUIESCE_UID=123 DEPLOY_QUIESCE_TIMEOUT_SECONDS=0 \
        bash "$script" "$@"
}

quiesce "$candidate_path" "$bin/php" e-sign-laravel >/dev/null || fail 'an idle application was not proved quiet'
echo "an idle application is quiescent"

make_process 201 123 php "$temporary/other-app" php artisan queue:work
make_process 202 456 php "$stable" php artisan esign:queue:work-bounded
make_process 203 123 bash "$stable" bash -c 'tail -f storage/logs/artisan'
quiesce "$candidate_path" "$bin/php" e-sign-laravel >/dev/null \
    || fail "another application's, another user's or a non-PHP process blocked the deploy"
echo "other applications', other users' and non-PHP processes are ignored"

for case in php versioned-php php-cgi absolute-artisan; do
    case $case in
        php) make_process 301 123 php "$stable" php artisan schedule:run ;;
        # /usr/bin/php is commonly an alternatives link, so /proc/<pid>/exe names php8.5.
        versioned-php) make_process 301 123 php8.5 "$stable" php -d memory_limit=1G artisan esign:queue:work-bounded ;;
        php-cgi) make_process 301 123 php-cgi "$stable" php-cgi artisan schedule:run ;;
        absolute-artisan) make_process 301 123 php8.5 "$home" php "$stable/artisan" esign:queue:work-bounded ;;
    esac
    if quiesce "$candidate_path" "$bin/php" e-sign-laravel >"$temporary/out" 2>&1; then
        fail "a live eSign Artisan process was accepted ($case)"
    fi
    grep -qF 'Timed out waiting for eSign Artisan process(es): 301' "$temporary/out" \
        || fail "unexpected refusal ($case): $(cat "$temporary/out")"
    rm -rf "${proc:?}/301"
done
echo "a live eSign Artisan process stops the deploy, whatever the PHP binary is called"

for args in \
    ".deployments/other/releases/candidate|$bin/php|e-sign-laravel" \
    "$candidate_path|$bin/php|other-laravel" \
    "$candidate_path|$temporary/missing-php|e-sign-laravel"; do
    IFS='|' read -r candidate php stable_path <<<"$args"
    if quiesce "$candidate" "$php" "$stable_path" >/dev/null 2>&1; then
        fail "malformed arguments were accepted: $args"
    fi
done
echo "malformed hook arguments are refused"

echo "quiesce.sh checks passed"

#!/usr/bin/env bash
# scripts/deploy/verify-live.sh against a recording ssh: with ESIGN_ORIGIN_URL the readiness
# request is pinned to the host's loopback under the site's name; without it the request goes to
# the site URL as before; a non-loopback or malformed origin is refused before anything connects.
set -euo pipefail

repository=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
script="$repository/scripts/deploy/verify-live.sh"
temporary=$(cd "$(mktemp -d)" && pwd -P)
trap 'rm -rf "$temporary"' EXIT

fail() {
    echo "FAIL: $*" >&2
    exit 1
}

bin="$temporary/bin"
mkdir -p "$bin"
cat >"$bin/ssh" <<'SSH'
#!/usr/bin/env bash
printf '%s\n' "$2" >>"$FAKE_SSH_LOG"
cat >/dev/null
SSH
chmod +x "$bin/ssh"
export FAKE_SSH_LOG="$temporary/ssh.log"

verify() {
    : >"$FAKE_SSH_LOG"
    env PATH="$bin:$PATH" \
        DEPLOY_SSH_TARGET=deploy@host.example.test \
        DEPLOY_PHP_BINARY=/usr/bin/php \
        DEPLOY_STABLE_DIR=e-sign-laravel \
        DEPLOY_SITE_URL=https://esign.example.test \
        DEPLOY_SOURCE_COMMIT=abc123 \
        DEPLOY_LIVE_COMMIT=abc123 \
        DEPLOY_LIVE_STATE=serving \
        DEPLOYMENT_MODE=atomic \
        "$@" bash "$script"
}

verify ESIGN_ORIGIN_URL=https://127.0.0.1 >/dev/null || fail 'a loopback origin was refused'
[ "$(wc -l <"$FAKE_SSH_LOG")" -eq 2 ] || fail 'expected the doctor and the readiness calls'
grep -qF 'esign:doctor' "$FAKE_SSH_LOG" || fail 'esign:doctor did not run'
tail -1 "$FAKE_SSH_LOG" | grep -qF 'https://esign.example.test /usr/bin/php esign.example.test:443:127.0.0.1:443' \
    || fail "the readiness request was not pinned to loopback: $(tail -1 "$FAKE_SSH_LOG")"
echo "the readiness request connects to the host's loopback under the site's name"

verify ESIGN_ORIGIN_URL=https://127.0.0.1:8443 >/dev/null || fail 'a loopback origin with a port was refused'
tail -1 "$FAKE_SSH_LOG" | grep -qF 'esign.example.test:443:127.0.0.1:8443' || fail 'the origin port was ignored'

verify >/dev/null || fail 'verification without an origin was refused'
tail -1 "$FAKE_SSH_LOG" | grep -qE "https://esign\.example\.test /usr/bin/php '' *$" \
    || fail "without an origin the request was still pinned: $(tail -1 "$FAKE_SSH_LOG")"
echo "without an origin the request goes to the site URL"

for origin in https://10.0.0.1 http://127.0.0.1 'https://127.0.0.1/x' 'https://127.0.0.1;id' https://localhost; do
    if verify ESIGN_ORIGIN_URL="$origin" >/dev/null 2>&1; then fail "origin '$origin' was accepted"; fi
    [ ! -s "$FAKE_SSH_LOG" ] || fail "ssh ran before origin '$origin' was refused"
done
echo "a non-loopback or malformed origin is refused before anything connects"

echo "verify-live.sh checks passed"

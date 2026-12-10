#!/usr/bin/env bash
#
# Runner-side verification run by the shared deployment action after it has selected the
# release, brought the application up, restored cron and proven the site healthy.
#
#   1. esign:doctor, the install check. Its scheduler check reads a heartbeat the scheduler writes
#      every minute, which a brand-new install has not written yet, so a failure is retried for two
#      minutes after cron is restored. Output is shown only on failure: this log is public, and a
#      passing run has nothing to act on.
#   2. document_isolation as served by the web handler. Uploads are read in web requests, so
#      process isolation has to be confirmed where they run: /health/ready is served by the web
#      handler (docs/adr/0006). It is asked from the server, with the token read from the cached
#      configuration, so the token never leaves the host. Only the document_isolation probe
#      decides here; an unrelated backlog warning must not fail a deploy.
#
# ESIGN_ORIGIN_URL, when set (the deploy job sets it beside the action's origin-url), is the
# loopback address where the host's own web server answers for DEPLOY_SITE_URL. The readiness
# request then connects there, keeping the site's name as Host and TLS SNI, instead of going out
# through the CDN to whatever the public name currently resolves to. It must be
# https://127.x.x.x[:port]: certificate verification is skipped for that loopback request only,
# because the origin certificate is self-signed.
set -euo pipefail

: "${DEPLOY_SSH_TARGET:?}"
: "${DEPLOY_PHP_BINARY:?}"
: "${DEPLOY_STABLE_DIR:?}"
: "${DEPLOY_SITE_URL:?}"
: "${DEPLOY_SOURCE_COMMIT:?}"
: "${DEPLOY_LIVE_COMMIT:?}"
: "${DEPLOY_LIVE_STATE:?}"

test "${DEPLOYMENT_MODE:-}" = atomic
test "$DEPLOY_STABLE_DIR" = e-sign-laravel
# The selected release must be the one this run built, and it must be serving.
test "$DEPLOY_LIVE_COMMIT" = "$DEPLOY_SOURCE_COMMIT"
test "$DEPLOY_LIVE_STATE" = serving

connect_to=
if [ -n "${ESIGN_ORIGIN_URL:-}" ]; then
    origin_pattern='^https://(127\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3})(:([0-9]{1,5}))?/?$'
    site_pattern='^https://([A-Za-z0-9.-]+)(:([0-9]{1,5}))?(/.*)?$'
    if [[ ! $ESIGN_ORIGIN_URL =~ $origin_pattern ]]; then
        echo "::error::ESIGN_ORIGIN_URL must be https://<127.x.x.x>[:port]." >&2
        exit 2
    fi
    origin_address=${BASH_REMATCH[1]}
    origin_port=${BASH_REMATCH[3]:-443}
    if [[ ! $DEPLOY_SITE_URL =~ $site_pattern ]]; then
        echo "::error::An origin override needs an https:// site URL." >&2
        exit 2
    fi
    connect_to="${BASH_REMATCH[1]}:${BASH_REMATCH[3]:-443}:$origin_address:$origin_port"
fi

doctor_out=$(mktemp)
trap 'rm -f "$doctor_out"' EXIT
for attempt in 1 2 3; do
    # shellcheck disable=SC2029 # Validated action outputs expand on the runner by design.
    if ssh "$DEPLOY_SSH_TARGET" \
        "cd \"\$HOME/$DEPLOY_STABLE_DIR\" && $DEPLOY_PHP_BINARY -d memory_limit=1G artisan esign:doctor" \
        >"$doctor_out" 2>&1; then
        echo "esign:doctor: all checks passed."
        break
    fi
    if [ "$attempt" -eq 3 ]; then
        cat "$doctor_out"
        exit 1
    fi
    sleep 60
done

# shellcheck disable=SC2029 # printf quotes validated action inputs for the remote shell.
ssh "$DEPLOY_SSH_TARGET" \
    "bash -s -- $(printf '%q ' "$DEPLOY_STABLE_DIR" "$DEPLOY_SITE_URL" "$DEPLOY_PHP_BINARY" "$connect_to")" <<'REMOTE'
set -euo pipefail
php=$3
origin=()
if [ -n "$4" ]; then
    # Loopback only (validated on the runner); the origin certificate is self-signed.
    origin=(--connect-to "$4" --insecure)
fi
cd "$HOME/$1"
# The cached configuration refers to application classes, so it needs the autoloader.
token=$("$php" -d display_errors=stderr -r 'require "vendor/autoload.php"; $config = require "bootstrap/cache/config.php"; echo $config["esign"]["health_token"] ?? "";')
if [ -z "$token" ]; then
    echo "::error::ESIGN_HEALTH_TOKEN is not set, so /health/ready cannot report its probes." >&2
    exit 1
fi
printf 'header = "Authorization: Bearer %s"\n' "$token" \
    | curl --silent --show-error --max-time 60 ${origin[@]+"${origin[@]}"} --config - "$2/health/ready" \
    | "$php" -r '
        $probe = json_decode((string) stream_get_contents(STDIN), true)["probes"]["document_isolation"] ?? null;
        if (! is_array($probe)) {
            fwrite(STDERR, "::error::/health/ready did not report a document_isolation probe.\n");
            exit(1);
        }
        echo "document_isolation: ", $probe["status"], ": ", $probe["message"], "\n";
        exit($probe["status"] === "ok" ? 0 : 1);
      '
REMOTE

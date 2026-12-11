#!/usr/bin/env bash
#
# The Compose end-to-end smoke test (issue #37): one agreement, signed end to end against the
# production image as it runs in production, with a worker killed mid-finalization.
#
#   web + worker roles  ·  MySQL 8.4  ·  Garage (S3)  ·  the synthetic seal fixtures
#   ·  a per-run OAuth signing pair, in the web role alone
#
# 1. Start MySQL and Garage; give Garage a layout, a bucket and a key; write the env file.
# 2. Run the release migration against the disposable database (the `esign-migrate` step a
#    deployment runs), start the web and worker roles behind TLS.
# 3. The scenario both profiles share (scripts/e2e/scenario.sh): create and send through the
#    facade, sign as the guest, kill the worker with SIGKILL inside the finalization job, recover,
#    download the sealed PDF and re-verify every artifact. Here recovery is a fresh worker and
#    `esign:finalization:resume`, the product's own recovery for a crashed finalization, and the
#    artifacts are re-read from Garage by the worker, the only role with the seal material.
#
# Needs: docker compose, python3, an image tagged $ESIGN_IMAGE (default bwh-esign:ci).
# Usage: scripts/e2e/compose-smoke.sh
set -euo pipefail

# shellcheck source=scripts/e2e/scenario.sh
source "$(dirname "$0")/scenario.sh"
cd "$(dirname "$0")/../../tests/EndToEnd/compose"

export ESIGN_IMAGE="${ESIGN_IMAGE:-bwh-esign:ci}"
COMPOSE=(docker compose -f docker-compose.yml)
DB_ROOT=(-uroot -pesign-e2e-synthetic-root esign)

dump() {
    log "Failure: container logs"
    "${COMPOSE[@]}" ps -a || true
    "${COMPOSE[@]}" logs --no-color --tail=200 esign esign-worker garage 2>&1 || true
}
trap 'status=$?; [ "$status" -ne 0 ] && dump; "${COMPOSE[@]}" --profile release down -v --remove-orphans >/dev/null 2>&1 || true; rm -f e2e.env e2e-oauth.env caddy-root.crt; exit "$status"' EXIT

sql() {
    "${COMPOSE[@]}" exec -T mysql mysql -N -B "${DB_ROOT[@]}" -e "$1" 2>/dev/null
}

sql_session() {
    "${COMPOSE[@]}" exec -T mysql mysql "${DB_ROOT[@]}" -e "$1"
}

# --- 1. Storage and database --------------------------------------------------------------
: > e2e.env
: > e2e-oauth.env
log "Starting MySQL and Garage"
"${COMPOSE[@]}" up -d --wait mysql garage mailpit

garage() { "${COMPOSE[@]}" exec -T garage /garage "$@" 2>/dev/null; }

for _ in $(seq 1 30); do
    node=$(garage status | awk '/HEALTHY NODES/{getline; getline; print $1}')
    [ -n "${node:-}" ] && break
    sleep 1
done
[ -n "${node:-}" ] || { echo "Garage never reported a node"; exit 1; }

garage layout assign -z dc1 -c 1G "$node" >/dev/null
garage layout apply --version 1 >/dev/null
garage bucket create esign-e2e >/dev/null
keys=$(garage key create esign-e2e)
access_key=$(awk -F': *' '/Key ID/{print $2}' <<<"$keys" | tr -d '[:space:]')
secret_key=$(awk -F': *' '/Secret key/{print $2}' <<<"$keys" | tr -d '[:space:]')
garage bucket allow --read --write --owner esign-e2e --key esign-e2e >/dev/null
[ -n "$access_key" ] && [ -n "$secret_key" ] || { echo "Garage issued no key"; exit 1; }

# The OAuth server's token signing pair, generated per run and handed over as a deployment does:
# one line each, newlines written as \n (docs/operations/agent-oauth.md), in an env file of its
# own that only the web role reads (docs/operations/deploy-docker.md).
one_line() { awk '{printf "%s\\n", $0}'; }
oauth_private=$(openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 2>/dev/null)
oauth_public=$(printf '%s\n' "$oauth_private" | openssl pkey -pubout)

cat > e2e.env <<ENV
APP_NAME="BWH eSign E2E"
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:$(openssl rand -base64 32)
APP_URL=https://localhost:8443
TRUSTED_PROXIES=*
LOG_CHANNEL=stderr
DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=esign
DB_USERNAME=esign
DB_PASSWORD=esign-e2e-synthetic
SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=30
MAIL_MAILER=smtp
MAIL_HOST=mailpit
MAIL_PORT=1025
MAIL_FROM_ADDRESS=esign@e2e.example.test
ESIGN_DOCUMENTS_DRIVER=s3
ESIGN_DOCUMENTS_AWS_ACCESS_KEY_ID=${access_key}
ESIGN_DOCUMENTS_AWS_SECRET_ACCESS_KEY=${secret_key}
ESIGN_DOCUMENTS_AWS_DEFAULT_REGION=garage
ESIGN_DOCUMENTS_AWS_BUCKET=esign-e2e
ESIGN_DOCUMENTS_AWS_ENDPOINT=http://garage:3900
ESIGN_DOCUMENTS_AWS_USE_PATH_STYLE_ENDPOINT=true
ESIGN_SEAL_KEY_ID=fixture-seal-2026-a
ESIGN_SEAL_CERTIFICATE_PATH=/keys/seal.test.crt
ESIGN_SEAL_PRIVATE_KEY_PATH=/keys/seal.test.pkey
ESIGN_SEAL_CHAIN_PATH=/keys/root.test.crt
ESIGN_FINALIZATION_RESUME_AFTER_MINUTES=1
ESIGN_SEAL_READINESS=attested
ENV

cat > e2e-oauth.env <<ENV
PASSPORT_PRIVATE_KEY="$(printf '%s\n' "$oauth_private" | one_line)"
PASSPORT_PUBLIC_KEY="$(printf '%s\n' "$oauth_public" | one_line)"
ENV

# --- 2. Release, roles ------------------------------------------------------------------------
log "Running the release migration"
"${COMPOSE[@]}" --profile release run --rm esign-migrate

log "Starting the web and worker roles behind TLS"
"${COMPOSE[@]}" up -d esign esign-worker proxy
CA="$PWD/caddy-root.crt"
for i in $(seq 1 60); do
    "${COMPOSE[@]}" cp proxy:/data/caddy/pki/authorities/local/root.crt "$CA" >/dev/null 2>&1 \
        && curl -fsS --cacert "$CA" https://localhost:8443/up >/dev/null 2>&1 \
        && { echo "web up behind TLS after ${i}s"; break; }
    sleep 1
done
curl -fsS --cacert "$CA" https://localhost:8443/up >/dev/null
BASE=https://localhost:8443

# --- 3. The shared scenario -----------------------------------------------------------------------
artisan() { "${COMPOSE[@]}" exec -T esign php artisan "$@"; }

# The web role holds no seal key: it sends on the worker's attestation that the key is usable.
# The worker holds no OAuth key: the agent walk-through (e2e_oauth) then shows the split works,
# with the worker sending the agent's invitations without it.
profile_ready() {
    local attested=""
    for _ in $(seq 1 30); do
        [ "$(sql "SELECT COUNT(*) FROM seal_readiness_attestations WHERE key_id='fixture-seal-2026-a'")" = 1 ] && { attested=1; break; }
        sleep 1
    done
    [ -n "$attested" ] || die "The worker never attested seal readiness"
    "${COMPOSE[@]}" exec -T esign test ! -e /keys/seal.test.pkey || die "The web role can see the private key"
    "${COMPOSE[@]}" exec -T esign-worker sh -c 'test -z "${PASSPORT_PRIVATE_KEY:-}${PASSPORT_PUBLIC_KEY:-}"' \
        || die "The worker role holds the OAuth signing pair"
    "${COMPOSE[@]}" exec -T esign sh -c 'test -n "${PASSPORT_PRIVATE_KEY:-}" && test -n "${PASSPORT_PUBLIC_KEY:-}"' \
        || die "The web role is missing the OAuth signing pair"
}

worker_stop() { "${COMPOSE[@]}" stop esign-worker >/dev/null; }
worker_start() { "${COMPOSE[@]}" start esign-worker >/dev/null; }
worker_kill() { "${COMPOSE[@]}" kill -s SIGKILL esign-worker; }

# A fresh worker, then the resume command once the envelope counts as stalled
# (ESIGN_FINALIZATION_RESUME_AFTER_MINUTES=1).
worker_recover() {
    "${COMPOSE[@]}" start esign-worker >/dev/null
    sleep 65
    artisan esign:finalization:resume
}

verify_artifacts() { "${COMPOSE[@]}" exec -T esign-worker php artisan esign:artifacts:verify; }

e2e_run

log "Compose end-to-end smoke test passed"

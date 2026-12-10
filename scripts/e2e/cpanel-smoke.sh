#!/usr/bin/env bash
#
# The cPanel end-to-end smoke test and backup/restore drill (issue #37): the release bundle,
# installed as docs/operations/cpanel.md installs it, signs one agreement end to end with its
# queue worker killed mid-finalization; then it is backed up, wiped, and restored into a fresh
# drill environment as docs/operations/backups.md describes, and must verify there.
#
#   release bundle  ·  PHP-FPM behind TLS  ·  cron-driven bounded worker  ·  MySQL  ·  local disk
#
# 1. Install the bundle under a stand-in hosting account: checksum, unpack, `.env` from
#    `.env.example`, `key:generate`, a dedicated database and user, the seal certificate and key
#    under ~/.config/esign/keys at 0440, `migrate --force` and the provider identity check.
# 2. Serve `public/` with PHP-FPM behind an nginx TLS front (the stand-in for the account's
#    vhost), and "cron": the two documented lines, `schedule:run` once a minute and
#    `esign:queue:work-bounded` every E2E_TICK seconds. The worker line runs more often than
#    cron's minute to keep the job short. That is safe for the same reason cron overlap is: the
#    database lease lets one bounded worker run at a time, and every extra tick exercises it.
#    `esign:doctor` and `/health/ready` must both pass, `document_isolation` included, before
#    isolation is switched to `process` as the runbook says.
# 3. The scenario both profiles share (scripts/e2e/scenario.sh). Here the queue worker is the
#    process the bounded command runs in. It is killed with SIGKILL inside the finalization job
#    and nothing is run by hand afterwards: cron keeps ticking, ticks refuse to start a second
#    worker while the dead one's lease is live, a later tick takes the expired lease over, and
#    the scheduler's `finalization:resume` sweep re-queues the envelope for it.
# 4. Backup: `mysqldump`, `esign:backup:manifest` beside it, the documents directory, and `.env`.
#    Then the live database and documents are destroyed.
# 5. Restore into a fresh unpack of the bundle with the drill configuration (APP_ENV=drill,
#    ESIGN_RESTORE_DRILL=1, a different database, certificates but no private key). With the
#    database restored and the documents not yet, `esign:restore:verify` must fail; with both,
#    it and `esign:artifacts:verify` must pass, and the executed PDF must download through the
#    facade with its recorded digest.
#
# Needs: bash, python3, openssl, curl, rsync, nginx, PHP 8.5 CLI and PHP-FPM of the same version
# with the extensions docs/operations/cpanel.md lists, a MySQL 8 server and an SMTP sink.
#
# Environment:
#   E2E_BUNDLE            the release bundle (scripts/build-release.sh), with its .sha256 beside it
#   E2E_MYSQL             command prefix that runs MySQL's own client tools where the server runs,
#                         e.g. "docker exec -i <container>"; root-only operations go through it
#   E2E_DB_HOST/PORT      where the application reaches MySQL (127.0.0.1 / 3306)
#   E2E_DB_ROOT_PASSWORD  the server's root password (root)
#   E2E_SMTP_HOST/PORT    the SMTP sink (127.0.0.1 / 1025)
#   E2E_TICK              seconds between bounded-worker ticks (15)
#   E2E_PHP, E2E_PHP_FPM  the PHP CLI and FPM binaries (found on PATH)
#   E2E_WORK              scratch directory (a new temporary directory)
#
# Usage: E2E_BUNDLE=dist/bwh-esign-x.tar.gz E2E_MYSQL="docker exec -i mysql" scripts/e2e/cpanel-smoke.sh
set -euo pipefail

# shellcheck source=scripts/e2e/scenario.sh
source "$(dirname "$0")/scenario.sh"
REPO="$(cd "$(dirname "$0")/../.." && pwd)"

: "${E2E_BUNDLE:?set E2E_BUNDLE to the release bundle}"
: "${E2E_MYSQL:?set E2E_MYSQL to a command prefix that runs mysql where the server runs}"
read -r -a IN_SERVER <<<"$E2E_MYSQL"
BUNDLE="$(cd "$(dirname "$E2E_BUNDLE")" && pwd)/$(basename "$E2E_BUNDLE")"
DB_HOST="${E2E_DB_HOST:-127.0.0.1}"
DB_PORT="${E2E_DB_PORT:-3306}"
DB_ROOT_PASSWORD="${E2E_DB_ROOT_PASSWORD:-root}"
DB_PASSWORD=esign-cpanel-synthetic
TICK="${E2E_TICK:-15}"
PHP="${E2E_PHP:-$(command -v php)}"
PHP_MM=$("$PHP" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
PHP_FPM="${E2E_PHP_FPM:-$(command -v "php-fpm${PHP_MM}" || command -v php-fpm || true)}"
[ -n "$PHP_FPM" ] || die "No PHP-FPM binary found; set E2E_PHP_FPM"
WORK="${E2E_WORK:-$(mktemp -d "${TMPDIR:-/tmp}/esign-cpanel.XXXXXX")}"
mkdir -p "$WORK"
WORK="$(cd "$WORK" && pwd)"

ACCOUNT="$WORK/home"                       # the hosting account's home directory
APP="$ACCOUNT/bwh-esign"                   # the install, outside the web-served tree
KEYS="$ACCOUNT/.config/esign/keys"
BACKUP="$WORK/backup"
DRILL_APP="$WORK/drill/bwh-esign"          # the throwaway restore environment
DB_NAME=esign
PORT=8443
BASE="https://localhost:${PORT}"
CA="$WORK/tls/ca.crt"
FPM_PORT=9085

mysql_root() { "${IN_SERVER[@]}" mysql -uroot -p"$DB_ROOT_PASSWORD" "$@"; }
sql() { mysql_root -N -B "$DB_NAME" -e "$1" 2>/dev/null; }
sql_session() { mysql_root "$DB_NAME" -e "$1"; }
artisan() { (cd "$APP" && "$PHP" -d memory_limit=1G artisan "$@"); }

# Set KEY=VALUE in an env file, replacing the line that sets it or appending one.
set_env() {
    local file="$1" key="$2" value="$3"
    if grep -q "^${key}=" "$file"; then
        K="$key" V="$value" awk 'index($0, ENVIRON["K"]"=") == 1 { print ENVIRON["K"]"="ENVIRON["V"]; next } { print }' \
            "$file" > "$file.new"
        mv "$file.new" "$file"
    else
        printf '%s=%s\n' "$key" "$value" >> "$file"
    fi
}

# --- Cron --------------------------------------------------------------------------------------
# The two lines docs/operations/cpanel.md installs, fired the way cron fires them: detached, never
# waited for, so a slow run overlaps the next tick. Output goes to logs here, not /dev/null.
CRON_PID=""
cron_loop() {
    local last_minute="" next_worker=0 now
    while :; do
        now=$(date +%s)
        if [ "$((now / 60))" != "$last_minute" ]; then
            last_minute=$((now / 60))
            (cd "$APP" && exec "$PHP" -d memory_limit=1G artisan schedule:run >> "$WORK/cron-scheduler.log" 2>&1) &
        fi
        if [ "$now" -ge "$next_worker" ]; then
            next_worker=$((now + TICK))
            (cd "$APP" && exec "$PHP" -d memory_limit=1G artisan esign:queue:work-bounded >> "$WORK/cron-worker.log" 2>&1) &
        fi
        sleep 1
    done
}

cron_start() {
    cron_loop </dev/null >/dev/null 2>&1 &
    CRON_PID=$!
}

# Stop cron, then wait until nothing it started is still running.
cron_stop() {
    [ -n "$CRON_PID" ] && kill "$CRON_PID" 2>/dev/null && wait "$CRON_PID" 2>/dev/null || true
    CRON_PID=""
    for _ in $(seq 1 120); do
        pgrep -f 'artisan (esign:queue:work-bounded|schedule:run)' >/dev/null || return 0
        sleep 1
    done
    echo "A cron-started process never exited" >&2
    return 1
}

# --- Web ---------------------------------------------------------------------------------------
web_start() {
    local root="$1"
    mkdir -p "$WORK/nginx"/{body,fastcgi,proxy,scgi,uwsgi}
    cat > "$WORK/php-fpm.conf" <<CONF
[global]
pid = $WORK/php-fpm.pid
error_log = $WORK/php-fpm.log
daemonize = yes

[esign]
listen = 127.0.0.1:${FPM_PORT}
pm = static
pm.max_children = 4
catch_workers_output = yes
php_admin_value[memory_limit] = 1G
php_admin_value[max_execution_time] = 300
php_admin_value[upload_max_filesize] = 64M
php_admin_value[post_max_size] = 64M
CONF
    cat > "$WORK/nginx.conf" <<CONF
$( [ "$(id -u)" = 0 ] && echo 'user root;' )
pid $WORK/nginx.pid;
error_log $WORK/nginx-error.log;
events {}
http {
    include /etc/nginx/mime.types;
    access_log $WORK/nginx-access.log;
    client_body_temp_path $WORK/nginx/body;
    fastcgi_temp_path $WORK/nginx/fastcgi;
    proxy_temp_path $WORK/nginx/proxy;
    scgi_temp_path $WORK/nginx/scgi;
    uwsgi_temp_path $WORK/nginx/uwsgi;
    client_max_body_size 64m;

    server {
        listen 127.0.0.1:${PORT} ssl;
        server_name localhost;
        ssl_certificate $WORK/tls/tls.crt;
        ssl_certificate_key $WORK/tls/tls.key;
        root $root/public;
        index index.php;

        location / {
            try_files \$uri \$uri/ /index.php?\$query_string;
        }
        # The CGI variables Apache's handler would give PHP, written out rather than taken from
        # the distribution's fastcgi_params, which differ: Debian's sends HTTP_HOST without the
        # port, and every URL the application built would then point at :443.
        location ~ \.php\$ {
            fastcgi_param GATEWAY_INTERFACE CGI/1.1;
            fastcgi_param SERVER_SOFTWARE nginx;
            fastcgi_param SERVER_PROTOCOL \$server_protocol;
            fastcgi_param REQUEST_METHOD \$request_method;
            fastcgi_param REQUEST_URI \$request_uri;
            fastcgi_param QUERY_STRING \$query_string;
            fastcgi_param CONTENT_TYPE \$content_type;
            fastcgi_param CONTENT_LENGTH \$content_length;
            fastcgi_param SCRIPT_NAME \$fastcgi_script_name;
            fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
            fastcgi_param DOCUMENT_URI \$document_uri;
            fastcgi_param DOCUMENT_ROOT \$realpath_root;
            fastcgi_param REQUEST_SCHEME \$scheme;
            fastcgi_param HTTPS on;
            fastcgi_param HTTP_HOST \$http_host;
            fastcgi_param SERVER_NAME \$server_name;
            fastcgi_param SERVER_ADDR \$server_addr;
            fastcgi_param SERVER_PORT \$server_port;
            fastcgi_param REMOTE_ADDR \$remote_addr;
            fastcgi_param REMOTE_PORT \$remote_port;
            fastcgi_param REDIRECT_STATUS 200;
            fastcgi_pass 127.0.0.1:${FPM_PORT};
        }
    }
}
CONF
    local as_root=()
    [ "$(id -u)" = 0 ] && as_root=(-R)
    "$PHP_FPM" "${as_root[@]}" -y "$WORK/php-fpm.conf"
    nginx -e "$WORK/nginx-error.log" -c "$WORK/nginx.conf"

    for i in $(seq 1 30); do
        curl -fsS --cacert "$CA" "$BASE/up" >/dev/null 2>&1 && { echo "web up behind TLS after ${i}s"; return 0; }
        sleep 1
    done
    curl -fsS --cacert "$CA" "$BASE/up" >/dev/null
}

web_stop() {
    [ -f "$WORK/nginx.pid" ] && kill "$(cat "$WORK/nginx.pid")" 2>/dev/null || true
    [ -f "$WORK/php-fpm.pid" ] && kill "$(cat "$WORK/php-fpm.pid")" 2>/dev/null || true
    for _ in $(seq 1 20); do
        [ -f "$WORK/nginx.pid" ] || [ -f "$WORK/php-fpm.pid" ] || return 0
        sleep 0.5
    done
}

dump() {
    log "Failure: logs"
    for file in "$WORK"/cron-worker.log "$WORK"/cron-scheduler.log "$WORK"/php-fpm.log "$WORK"/nginx-error.log \
        "$APP"/storage/logs/laravel.log "$DRILL_APP"/storage/logs/laravel.log; do
        [ -f "$file" ] && { echo "--- $file"; tail -n 150 "$file"; }
    done
    return 0
}
trap 'status=$?; [ "$status" -ne 0 ] && dump; cron_stop >/dev/null 2>&1 || true; web_stop; exit "$status"' EXIT

# --- 1. Install ----------------------------------------------------------------------------------
log "Installing the release bundle"
(cd "$(dirname "$BUNDLE")" && sha256sum -c "$(basename "$BUNDLE").sha256")
mkdir -p "$APP"
tar -xzf "$BUNDLE" -C "$APP"
[ ! -e "$APP/.env" ] || die "The bundle ships a .env"

fpm_mm=$("$PHP_FPM" -v | sed -nE '1s/^PHP ([0-9]+\.[0-9]+).*/\1/p')
[ "$fpm_mm" = "$PHP_MM" ] || die "PHP-FPM is ${fpm_mm} and the CLI ${PHP_MM}; the runbook requires one version for both"

mysql_root -e "CREATE DATABASE ${DB_NAME} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE USER 'esign'@'%' IDENTIFIED BY '${DB_PASSWORD}';
    GRANT ALL PRIVILEGES ON ${DB_NAME}.* TO 'esign'@'%';" 2>/dev/null

# Seal material lives outside the application directory, readable by the account alone.
mkdir -p "$KEYS"
cp "$REPO"/tests/Fixtures/crypto/{seal.test.crt,seal.test.pkey,root.test.crt} "$KEYS/"
chmod 0440 "$KEYS"/*
chmod 0700 "$KEYS"

# `.env` is not in the bundle: it comes from the repository's .env.example, as the runbook says.
cp "$REPO/.env.example" "$APP/.env"
artisan key:generate --force --no-interaction >/dev/null
env_file="$APP/.env"
for setting in \
    'APP_NAME="BWH eSign cPanel E2E"' APP_ENV=production APP_DEBUG=false "APP_URL=${BASE}" \
    DB_CONNECTION=mysql "DB_HOST=${DB_HOST}" "DB_PORT=${DB_PORT}" "DB_DATABASE=${DB_NAME}" \
    DB_USERNAME=esign "DB_PASSWORD=${DB_PASSWORD}" \
    SESSION_DRIVER=database CACHE_STORE=database QUEUE_CONNECTION=database DB_QUEUE_RETRY_AFTER=30 \
    MAIL_MAILER=smtp "MAIL_HOST=${E2E_SMTP_HOST:-127.0.0.1}" "MAIL_PORT=${E2E_SMTP_PORT:-1025}" \
    MAIL_FROM_ADDRESS=esign@e2e.example.test \
    ESIGN_DOCUMENTS_DRIVER=local "ESIGN_DOCUMENTS_ISOLATION_PHP_BINARY=${PHP}" \
    "ESIGN_CPANEL_WEB_PHP_VERSION=${fpm_mm}" \
    ESIGN_SEAL_KEY_ID=fixture-seal-2026-a "ESIGN_SEAL_CERTIFICATE_PATH=${KEYS}/seal.test.crt" \
    "ESIGN_SEAL_PRIVATE_KEY_PATH=${KEYS}/seal.test.pkey" "ESIGN_SEAL_CHAIN_PATH=${KEYS}/root.test.crt" \
    ESIGN_HEALTH_TOKEN=cpanel-e2e-synthetic-health-token \
    ESIGN_FINALIZATION_RESUME_AFTER_MINUTES=1 ESIGN_QUEUE_MAX_TIME=20 ESIGN_QUEUE_LEASE_TTL=60; do
    set_env "$env_file" "${setting%%=*}" "${setting#*=}"
done

log "Migrating"
artisan migrate --force --no-interaction
artisan bherila-auth:provider-identity-cutover check

# The OAuth server's token signing pair, as the runbook has it on shared hosting: generated once
# into storage/, which every release shares (docs/operations/agent-oauth.md). The pair is what
# turns the server on; there is no other switch.
artisan passport:keys --no-interaction >/dev/null
[ -s "$APP/storage/oauth-private.key" ] && [ -s "$APP/storage/oauth-public.key" ] || die "passport:keys wrote no key pair"

# --- 2. Web, cron, diagnostics -------------------------------------------------------------------
log "Serving public/ with PHP-FPM behind TLS"
mkdir -p "$WORK/tls"
(
    cd "$WORK/tls"
    openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=cPanel E2E synthetic root' \
        -addext basicConstraints=critical,CA:TRUE -addext keyUsage=critical,keyCertSign,cRLSign \
        -keyout ca.key -out ca.crt 2>/dev/null
    openssl req -newkey rsa:2048 -nodes -subj /CN=localhost -keyout tls.key -out tls.csr 2>/dev/null
    printf '%s\n' 'subjectAltName=DNS:localhost,IP:127.0.0.1' 'basicConstraints=critical,CA:FALSE' \
        'keyUsage=critical,digitalSignature,keyEncipherment' 'extendedKeyUsage=serverAuth' \
        'authorityKeyIdentifier=keyid' 'subjectKeyIdentifier=hash' > leaf.ext
    openssl x509 -req -in tls.csr -CA ca.crt -CAkey ca.key -CAcreateserial -days 1 -extfile leaf.ext \
        -out tls.crt 2>/dev/null
)
web_start "$APP"

log "Starting cron"
cron_start

health() {
    curl -sS --cacert "$CA" -H 'Authorization: Bearer cpanel-e2e-synthetic-health-token' "$BASE/health/ready"
}
isolation_status() {
    python3 -c 'import json,sys; print(json.load(sys.stdin)["probes"]["document_isolation"]["status"])'
}

# The scheduler heartbeat check fails until cron has ticked once; give it a minute and a half.
log "esign:doctor and /health/ready"
doctor_ok=""
for _ in $(seq 1 18); do
    if artisan esign:doctor > "$WORK/doctor.txt" 2>&1; then doctor_ok=1; break; fi
    sleep 5
done
cat "$WORK/doctor.txt"
[ -n "$doctor_ok" ] || die "esign:doctor did not pass"
grep -E 'document_isolation' "$WORK/doctor.txt" | grep -qiw ok || die "esign:doctor does not report document_isolation ok"
web_isolation=$(health | isolation_status)
[ "$web_isolation" = ok ] || { health; echo; die "/health/ready reports document_isolation '${web_isolation}'"; }

# Both report ok, so require the child process from here on (docs/operations/cpanel.md).
set_env "$env_file" ESIGN_DOCUMENTS_ISOLATION process
artisan esign:doctor >/dev/null || die "esign:doctor fails with ESIGN_DOCUMENTS_ISOLATION=process"
[ "$(health | isolation_status)" = ok ] || die "/health/ready fails with ESIGN_DOCUMENTS_ISOLATION=process"

# --- 3. The shared scenario ----------------------------------------------------------------------
worker_stop() { cron_stop || die "Cron did not stop"; }
worker_start() { cron_start; }

KILLED_AT_LINE=0
worker_kill() {
    KILLED_AT_LINE=$(wc -l < "$WORK/cron-worker.log")
    pkill -KILL -f 'artisan esign:queue:work-bounded'
    for _ in $(seq 1 20); do
        pgrep -f 'artisan esign:queue:work-bounded' >/dev/null || { echo "bounded worker killed"; return 0; }
        sleep 0.25
    done
    # A tick may have started in between; that one must refuse on the dead worker's lease.
    echo "bounded worker killed; a newer tick is running"
}

# Nothing by hand: cron is still ticking. The lease expires (ESIGN_QUEUE_LEASE_TTL), a tick takes
# it over, and the five-minute `finalization:resume` sweep re-queues the envelope once it has
# waited ESIGN_FINALIZATION_RESUME_AFTER_MINUTES.
worker_recover() {
    echo "cron keeps ticking; waiting for the lease to expire and the resume sweep to run"
}
E2E_COMPLETION_TIMEOUT=480

verify_artifacts() { artisan esign:artifacts:verify; }

e2e_run

log "Checking how the recovery happened"
refusals=$(tail -n +"$((KILLED_AT_LINE + 1))" "$WORK/cron-worker.log" | grep -c 'already held by a live worker' || true)
[ "${refusals:-0}" -gt 0 ] || die "No tick refused to start while the killed worker's lease was live"
echo "${refusals} tick(s) refused to start a second worker on the dead worker's lease"
abandoned=$(sql "SELECT COUNT(*) FROM failed_jobs WHERE payload LIKE '%FinalizeEnvelope%'")
[ "${abandoned:-0}" -ge 1 ] || die "The killed finalization attempt was not retired by the worker that took the lease over"
echo "the killed attempt was retired, not re-run; the resume sweep's job completed the envelope"

# --- 4. Backup -----------------------------------------------------------------------------------
# docs/operations/backups.md, "What to back up". Cron keeps running, as it does in production.
# The manifest is compared exactly, so the backup waits for the queue to drain first: anything
# that happened between the dump and the manifest would be a real difference.
log "Backing up: database, manifest, documents, .env"
for _ in $(seq 1 60); do
    [ "$(sql "SELECT COUNT(*) FROM jobs")" = 0 ] && break
    sleep 1
done
stamp=$(date -u +%Y%m%dT%H%M%SZ)
mkdir -p "$BACKUP/documents" "$BACKUP/secrets"
"${IN_SERVER[@]}" mysqldump -uroot -p"$DB_ROOT_PASSWORD" --single-transaction --quick --routines --events \
    "$DB_NAME" > "$BACKUP/esign-${stamp}.sql" 2>/dev/null
artisan esign:backup:manifest --path="$BACKUP/esign-manifest.json"
rsync -a "$APP/storage/app/documents/" "$BACKUP/documents/"
cp "$APP/.env" "$BACKUP/secrets/.env"
echo "dump $(wc -c < "$BACKUP/esign-${stamp}.sql") bytes, $(find "$BACKUP/documents" -type f | wc -l) document object(s)"

log "Destroying the live instance: database, documents, install"
cron_stop || die "Cron did not stop"
web_stop
mysql_root -e "DROP DATABASE ${DB_NAME}" 2>/dev/null
rm -rf "$APP"

# --- 5. Restore drill ----------------------------------------------------------------------------
# docs/operations/backups.md, "The restore drill": a throwaway environment from the same release,
# the restored database under another name, the drill configuration, no private key.
log "Restoring into a fresh drill environment"
mkdir -p "$DRILL_APP" "$WORK/drill/certificates"
tar -xzf "$BUNDLE" -C "$DRILL_APP"
cp "$BACKUP/secrets/.env" "$DRILL_APP/.env"
cp "$KEYS/seal.test.crt" "$KEYS/root.test.crt" "$WORK/drill/certificates/"
APP="$DRILL_APP"
DB_NAME=esign_drill
env_file="$APP/.env"
for setting in \
    APP_ENV=drill ESIGN_RESTORE_DRILL=1 MAIL_MAILER=log QUEUE_CONNECTION=sync "DB_DATABASE=${DB_NAME}" \
    ESIGN_SEAL_KEY_ID= ESIGN_SEAL_CERTIFICATE_PATH= ESIGN_SEAL_PRIVATE_KEY_PATH= ESIGN_SEAL_CHAIN_PATH= \
    "ESIGN_SEAL_RETIRED_KEYS=fixture-seal-2026-a|$WORK/drill/certificates/seal.test.crt|$WORK/drill/certificates/root.test.crt"; do
    set_env "$env_file" "${setting%%=*}" "${setting#*=}"
done

mysql_root -e "CREATE DATABASE ${DB_NAME} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    GRANT ALL PRIVILEGES ON ${DB_NAME}.* TO 'esign'@'%';" 2>/dev/null
mysql_root "$DB_NAME" < "$BACKUP/esign-${stamp}.sql" 2>/dev/null
artisan config:clear >/dev/null

# The database alone is not a restore: with the documents still missing the drill must fail.
log "esign:restore:verify with the documents not yet restored (must fail)"
if artisan esign:restore:verify --manifest="$BACKUP/esign-manifest.json" > "$WORK/drill-without-documents.txt" 2>&1; then
    cat "$WORK/drill-without-documents.txt"
    die "esign:restore:verify passed without the documents"
fi
cat "$WORK/drill-without-documents.txt"
grep -q 'missing or unreadable' "$WORK/drill-without-documents.txt" || die "The failure does not name the missing objects"

rsync -a "$BACKUP/documents/" "$APP/storage/app/documents/"

log "esign:restore:verify with the database and documents restored"
artisan esign:restore:verify --manifest="$BACKUP/esign-manifest.json"
artisan esign:artifacts:verify

log "Downloading the executed PDF from the restored copy"
web_start "$APP"
drive download --key "$API_KEY" --envelope "$ENVELOPE" --sha256 "$DIGEST"

log "cPanel end-to-end smoke test and restore drill passed"

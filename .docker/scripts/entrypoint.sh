#!/bin/sh
# Role dispatcher for the BWH eSign image. The same image runs as web, worker, or scheduler.
#
# Laravel's caches are built here at container start, not at image build, so they capture the
# environment injected at runtime. Migrations are deliberately NOT run by the long-running roles:
# run the `release` role (or `php artisan migrate --force`) once per release from an operator step
# or a one-shot job so concurrent replicas never race.
set -eu

ROLE="${1:-web}"
[ $# -gt 0 ] && shift

# .docker/scripts/healthcheck.sh reads this to decide what "healthy" means for the role running
# in this container (nginx is only present for `web`; worker/scheduler are checked by process
# liveness instead). Written before exec, so it is in place for the very first HEALTHCHECK tick.
echo "$ROLE" > /tmp/esign-role

if [ "${APP_ENV:-production}" = "production" ]; then
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
fi

case "$ROLE" in
    web)
        # php-fpm on a unix socket in the background; nginx in the foreground as PID 1's child
        # so SIGTERM stops it cleanly. Both run as the unprivileged container user.
        php-fpm -D
        # In the dev target the master runs as root (bind mounts); make nginx workers www-data so
        # they can open the php-fpm socket. As a non-root user (production) the directive is invalid.
        if [ "$(id -u)" = "0" ]; then
            exec nginx -c /etc/nginx/nginx.conf -g 'daemon off; user www-data;'
        fi
        exec nginx -c /etc/nginx/nginx.conf -g 'daemon off;'
        ;;
    worker)
        # Bounded worker: exits after --max-time so the orchestrator restarts it with fresh code
        # and memory. Sealing jobs run here, so this is the only role that needs key material.
        #
        # Every queue the application dispatches to (mail, webhooks, and the connection's default,
        # DB_QUEUE, where FinalizeEnvelope and every unnamed job go), mail first so a notice never waits behind
        # sealing (docs/delivery/mail.md). Without `--queue` a worker serves only `default`,
        # and mail scheduling and sending, which go on ESIGN_MAIL_QUEUE, would never run: the
        # Compose end-to-end job found exactly that (issue #37). ESIGN_WORKER_QUEUES overrides
        # the list for a deployment that splits queues across workers.
        queues="${ESIGN_WORKER_QUEUES:-${ESIGN_MAIL_QUEUE:-mail},${ESIGN_WEBHOOK_QUEUE:-default},${DB_QUEUE:-default}}"
        # The worker is the only role the seal key is mounted into, so it is the one that can say
        # whether the key is usable. Recorded for the web role's send gate when
        # ESIGN_SEAL_READINESS=attested (issue #37); the scheduler re-queues the check every five
        # minutes. A failure is a recorded reason, never a reason not to start.
        if [ "${ESIGN_SEAL_READINESS:-local}" = "attested" ]; then
            php artisan esign:seal:attest || echo "esign:seal:attest could not record seal readiness" >&2
        fi
        # The worker alone gets 1280M (issue #297): finalization seals the whole document set in
        # this process, and an image-heavy set at the 100 MiB admission ceiling peaks at about
        # 840 MiB of PHP memory (docs/operations/capacity.md). The web and scheduler roles keep
        # the image's 512M (.docker/php/php.ini). A ceiling, not a reservation: the worker only
        # uses it while it seals a large set. `-d` wins over every ini file, so this is the one
        # place the worker's limit is set; ESIGN_WORKER_MEMORY_LIMIT changes it.
        exec php -d memory_limit="${ESIGN_WORKER_MEMORY_LIMIT:-1280M}" artisan queue:work --queue="$queues" --tries=3 --timeout=600 --sleep=3 --max-time=3600 "$@"
        ;;
    scheduler)
        exec sh -c 'while true; do php artisan schedule:run --no-interaction; sleep 60; done'
        ;;
    release)
        # The one-shot release step (docker-compose.prod.example.yml's esign-migrate): migrate,
        # then refuse a configuration that disagrees with a recorded provider identity cutover
        # (the setting off, or the provider client incomplete), which would otherwise answer every
        # protected request 503 once the new release starts. Passes while no cutover is recorded.
        # A failure exits non-zero before the pipeline restarts anything
        # (docs/operations/provider-identity.md).
        php artisan migrate --force
        exec php artisan bherila-auth:provider-identity-cutover check --no-ansi
        ;;
    artisan)
        exec php artisan "$@"
        ;;
    *)
        exec "$ROLE" "$@"
        ;;
esac

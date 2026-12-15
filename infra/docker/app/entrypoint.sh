#!/bin/sh
# Entry point of the StudyLoop image. The first argument names the role.
set -eu

cd /app

# Managed MySQL hands out its CA certificate as text (DB_CA_CERT). PDO wants
# a file, so write it once and point MYSQL_ATTR_SSL_CA at it.
if [ -n "${DB_CA_CERT:-}" ] && [ -z "${MYSQL_ATTR_SSL_CA:-}" ]; then
    ca_file="$(mktemp /tmp/db-ca.XXXXXX)"
    printf '%s\n' "$DB_CA_CERT" > "$ca_file"
    MYSQL_ATTR_SSL_CA="$ca_file"
    export MYSQL_ATTR_SSL_CA
fi

# Cache config, routes and views for this container's environment.
php artisan optimize --ansi >/dev/null

role="${1:-web}"
[ "$#" -gt 0 ] && shift

case "$role" in
    web)
        exec frankenphp php-server --root public/ --listen "0.0.0.0:${PORT:-8000}" "$@"
        ;;
    horizon)
        exec php artisan horizon "$@"
        ;;
    reverb)
        exec php artisan reverb:start --host=0.0.0.0 --port="${REVERB_SERVER_PORT:-8080}" "$@"
        ;;
    scheduler)
        exec php artisan schedule:work "$@"
        ;;
    predeploy)
        php artisan deploy:check
        exec php artisan migrate --force --isolated "$@"
        ;;
    seed)
        if [ "${APP_ENV:-}" = "production" ]; then
            echo "seed: refused in production" >&2
            exit 2
        fi
        exec php artisan db:seed --force "$@"
        ;;
    artisan)
        exec php artisan "$@"
        ;;
    *)
        echo "unknown role: $role (web, horizon, reverb, scheduler, predeploy, seed, artisan)" >&2
        exit 2
        ;;
esac

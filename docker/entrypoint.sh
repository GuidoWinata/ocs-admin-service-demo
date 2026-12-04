#!/bin/sh
set -eu

cd /var/www/html

# Allow container console commands without starting or migrating the web server.
if [ "$#" -gt 0 ] && [ "$1" != "apache2-foreground" ]; then
    exec "$@"
fi

if [ -z "${APP_KEY:-}" ]; then
    echo "OCS Central: set APP_KEY in the deployment environment. Keep it stable across redeployments." >&2
    exit 1
fi

case "${APP_URL:-}" in
    https://*) ;;
    *)
        echo "OCS Central: APP_URL must be the public HTTPS Central URL." >&2
        exit 1
        ;;
esac

# The account-free workflow belongs to the Windows loopback test server only.
export OCS_LOCAL_GUEST_ACCESS=false
export APP_DEBUG=false

for dir in \
    storage \
    storage/app \
    storage/app/private \
    storage/app/public \
    storage/framework \
    storage/framework/cache \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache \
    "$OCS_RELEASE_STORAGE_PATH"
do
    install -d -m 0775 -o www-data -g www-data "$dir"
done
chown -R www-data:www-data bootstrap/cache

case "$DB_CONNECTION" in
    sqlite)
        export DB_DATABASE="${DB_DATABASE:-/var/www/html/storage/app/ocs-central.sqlite}"
        case "$DB_DATABASE" in
            /*) ;;
            *)
                echo "OCS Central: DB_DATABASE must be an absolute path for SQLite." >&2
                exit 1
                ;;
        esac
        install -d -m 0775 -o www-data -g www-data "$(dirname "$DB_DATABASE")"
        if [ ! -e "$DB_DATABASE" ]; then
            runuser -u www-data -- touch "$DB_DATABASE"
        fi
        chown www-data:www-data "$DB_DATABASE"
        ;;
    mysql|mariadb)
        if [ -z "${DB_HOST:-}" ] || [ -z "${DB_DATABASE:-}" ] || [ -z "${DB_USERNAME:-}" ]; then
            echo "OCS Central: configure DB_HOST, DB_DATABASE and DB_USERNAME for MariaDB/MySQL." >&2
            exit 1
        fi
        ;;
    *)
        echo "OCS Central: supported DB_CONNECTION values are sqlite, mysql, mariadb." >&2
        exit 1
        ;;
esac

if [ -z "${OCS_TAURI_PUBLIC_KEY:-}" ]; then
    echo "OCS Central: OCS_TAURI_PUBLIC_KEY is missing; release uploads are disabled until configured." >&2
fi

# Build runtime caches only after Dokploy supplies the actual environment.
runuser -u www-data -- php artisan config:clear --no-interaction
runuser -u www-data -- php artisan config:cache --no-interaction

case "$OCS_RUN_MIGRATIONS" in
    true|1)
        runuser -u www-data -- php artisan migrate --force --no-interaction
        ;;
    false|0)
        echo "OCS Central: automatic migrations skipped."
        ;;
    *)
        echo "OCS Central: OCS_RUN_MIGRATIONS must be true or false." >&2
        exit 1
        ;;
esac

exec docker-php-entrypoint "$@"

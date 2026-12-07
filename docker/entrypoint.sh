#!/bin/sh
set -eu

cd /var/www/html

# Console commands do not start the web server.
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

export OCS_LOCAL_GUEST_ACCESS=false
export APP_DEBUG=false

if [ "${OCS_DEMO_MODE:-false}" = "true" ]; then
    echo "WARNING: OCS demo mode enabled. Anyone with access to this site can upload, publish and withdraw releases. Do not use a real school release catalog." >&2
fi

case "$DB_CONNECTION" in
    mysql|mariadb) ;;
    *)
        echo "OCS Central: DB_CONNECTION must be mysql or mariadb." >&2
        exit 1
        ;;
esac

if [ -z "${DB_HOST:-}" ] || [ -z "${DB_DATABASE:-}" ] || [ -z "${DB_USERNAME:-}" ]; then
    echo "OCS Central: configure DB_HOST, DB_DATABASE and DB_USERNAME." >&2
    exit 1
fi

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

if [ -z "${OCS_TAURI_PUBLIC_KEY:-}" ]; then
    echo "OCS Central: OCS_TAURI_PUBLIC_KEY is missing; release uploads are disabled until configured." >&2
fi

runuser -u www-data -- php artisan config:clear --no-interaction
runuser -u www-data -- php artisan config:cache --no-interaction

# SQL scripts are applied explicitly by the database administrator, never on boot.
runuser -u www-data -- php artisan ocs:db:check --no-interaction

exec docker-php-entrypoint "$@"

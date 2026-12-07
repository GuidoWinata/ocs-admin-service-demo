# syntax=docker/dockerfile:1
FROM php:8.4-apache-bookworm AS php-base

RUN set -eux; \
    docker-php-ext-install -j "$(nproc)" pdo_mysql; \
    a2enmod rewrite headers; \
    php -r 'foreach (["sodium", "pdo_mysql", "mbstring", "curl", "dom", "fileinfo", "openssl", "Zend OPcache"] as $ext) { if (!extension_loaded($ext)) { fwrite(STDERR, "Missing PHP extension: ".$ext.PHP_EOL); exit(1); } }'; \
    command -v runuser; \
    command -v curl

WORKDIR /var/www/html

FROM php-base AS build
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN apt-get update && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-progress --no-scripts --no-autoloader

COPY app/ app/
COPY bootstrap/ bootstrap/
COPY config/ config/
COPY database/factories/ database/factories/
COPY database/sql-scripts/ database/sql-scripts/
COPY database/seeders/ database/seeders/
COPY public/ public/
COPY resources/ resources/
COPY routes/ routes/
COPY artisan ./

# The release manager uses static public/release-admin.css and .js.
# It does not require a Node/Vite build.
RUN set -eux; \
    mkdir -p bootstrap/cache storage/app/private storage/app/public \
        storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs; \
    test -s database/sql-scripts/0001_create_users.sql; \
    test -s database/sql-scripts/0002_create_sessions_and_cache.sql; \
    test -s database/sql-scripts/0003_create_desktop_releases.sql; \
    test -s database/sql-scripts/0004_create_queue_tables.sql; \
    test ! -d database/migrations; \
    composer dump-autoload --no-dev --classmap-authoritative --no-interaction --no-scripts; \
    composer check-platform-reqs --no-dev; \
    php artisan package:discover --ansi --no-interaction

FROM php-base AS runtime
ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    LOG_LEVEL=info \
    DB_CONNECTION=mysql \
    SESSION_DRIVER=database \
    SESSION_SECURE_COOKIE=true \
    CACHE_STORE=database \
    QUEUE_CONNECTION=sync \
    OCS_DEMO_MODE=false \
    OCS_LOCAL_GUEST_ACCESS=false \
    OCS_RELEASE_STORAGE_PATH=/var/www/html/storage/app/desktop-releases

COPY --from=build /var/www/html/ /var/www/html/
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/99-ocs.ini
COPY --chmod=0755 docker/entrypoint.sh /usr/local/bin/ocs-entrypoint

RUN set -eux; \
    chown root:root /var/www/html; \
    chmod 0755 /var/www/html; \
    chown -R www-data:www-data storage bootstrap/cache; \
    sh -n /usr/local/bin/ocs-entrypoint; \
    apache2ctl configtest

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=90s --retries=3 \
    CMD curl --fail --silent --show-error --max-time 4 http://127.0.0.1/up || exit 1

ENTRYPOINT ["/usr/local/bin/ocs-entrypoint"]
CMD ["apache2-foreground"]

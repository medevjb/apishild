# syntax=docker/dockerfile:1
# APIShield control plane image (Laravel 13 on FrankenPHP, classic mode — ADR-0004).
# Build context: apps/backend. One image serves backend, horizon, scheduler and migrate.

FROM composer:2.11.1 AS composer

FROM dunglas/frankenphp:1.14.1-php8.4-trixie AS base
ARG UID=1000
ARG GID=1000
ENV SERVER_NAME=":8000" \
    COMPOSER_ALLOW_SUPERUSER=0 \
    XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/data
RUN install-php-extensions pdo_pgsql pgsql redis pcntl intl zip opcache bcmath sodium \
 && groupadd --gid "${GID}" app \
 && useradd --uid "${UID}" --gid app --create-home --shell /usr/sbin/nologin app \
 && setcap -r /usr/local/bin/frankenphp \
 && mkdir -p /data/caddy /config/caddy \
 && mkdir -p /app && chown -R app:app /data /config /app \
 && install -d -o app -g app -m 0755 /var/lib/apishield/envoy-config /var/run/apishield
COPY --from=composer /usr/bin/composer /usr/bin/composer
WORKDIR /app

FROM base AS vendor
COPY --chown=app:app composer.json composer.lock ./
USER app
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

FROM base AS runtime
COPY --chown=app:app . .
COPY --from=vendor --chown=app:app /app/vendor ./vendor
USER app
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
 && php artisan package:discover --ansi \
 && rm -rf tests \
 && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
EXPOSE 8000
HEALTHCHECK NONE
# Default command serves HTTP on :8000 via the image's Caddyfile (SERVER_NAME).

# CI-only target: adds dev dependencies and tests so live gateway checks (e.g. the
# deliberately invalid config test hook) run inside the stack against real Envoy.
# Never used by the default compose services.
FROM runtime AS ci
COPY --chown=app:app tests ./tests
# Empty .env: configuration comes from the container environment (dotenv never
# overrides it); the file only stops PHPUnit reporting the missing-file warning.
RUN composer install --no-interaction --no-progress --prefer-dist \
 && php artisan package:discover --ansi \
 && : > .env

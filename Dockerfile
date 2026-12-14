# syntax=docker/dockerfile:1
#
# Hôtel Evasion — image of the Laravel app served by FrankenPHP (Caddy + PHP in one process).
#   target "prod" (default): code and Composer dependencies baked in, no dev tools.
#   target "dev":            same runtime, the code is bind-mounted by compose.dev.yaml.
# See DOCKER.md.

FROM dunglas/frankenphp:1-php8.4-trixie AS base

# PHP extensions used by the app: PostgreSQL, exact money maths (bcmath), photos (gd, exif), intl, zip.
# Then drop the compiler toolchain the base image keeps ($PHPIZE_DEPS: gcc, make, binutils, kernel
# headers…): useless at runtime, thousands of scanner findings, and handy tools for an attacker.
# install-php-extensions marks every installed package as manual, so purging $PHPIZE_DEPS alone only
# drops the meta-packages: the real compilers, binutils and headers are listed by name (any
# architecture). Runtime libraries (libicu, libpng, libzip, libgomp…) are not matched and stay.
# Debian trixie (13) added libsframe1 to binutils; gcc-14-base stays (libgcc-s1 needs it, no tools).
# Finally apply the Debian security updates published since the base image.
RUN install-php-extensions pdo_pgsql pgsql bcmath intl exif gd zip opcache pcntl \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS $(dpkg-query -W -f='${Package}\n' | grep -E '^(binutils.*|libbinutils|libctf.*|libgprofng0|libsframe[0-9]+|cpp(-[0-9]+)?|gcc-[0-9]+|g\+\+-[0-9]+|lib(gcc|stdc\+\+)-[0-9]+-dev|libc6-dev|libc-dev-bin|linux-libc-dev|libcrypt-dev|libnsl-dev|libtirpc-dev|rpcsvc-proto|lib(asan|tsan|ubsan|hwasan|lsan)[0-9]+|libitm1|libcc1-0|libisl[0-9]+|libmpc3|libmpfr6|m4|pkgconf(-bin)?|libpkgconf3)$') \
    && apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php/app.ini $PHP_INI_DIR/conf.d/zz-app.ini
COPY docker/Caddyfile /etc/caddy/Caddyfile
COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod +x /usr/local/bin/app-entrypoint

# Run as an unprivileged user (allowed to bind ports 80/443).
RUN useradd --uid 1000 --create-home appuser \
    && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && chown -R appuser:appuser /data/caddy /config/caddy

WORKDIR /app
ENV SERVER_NAME=":80"

# Every stage runs unprivileged by default; a stage that installs files switches back to root
# for that, then ends on appuser again (see "prod").
USER appuser

ENTRYPOINT ["app-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]

# ---------------------------------------------------------------- development
FROM base AS dev
ENV APP_ENV=local
USER appuser

# ---------------------------------------------------------------- production
FROM base AS prod
USER root
ENV APP_ENV=production \
    APP_DEBUG=false

COPY docker/php/opcache-prod.ini $PHP_INI_DIR/conf.d/zz-opcache.ini

# Dependencies first (cached layer), then the code.
COPY --chown=appuser:appuser composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

COPY --chown=appuser:appuser . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
    && php artisan package:discover --ansi \
    && mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && ln -sfn ../storage/app/public public/storage \
    && chown -R appuser:appuser storage bootstrap/cache

USER appuser

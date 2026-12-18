FROM php:8.5.13-apache-bookworm AS runtime

ARG STASIS_DB_DRIVER=pgsql
ENV STASIS_DB_DRIVER=${STASIS_DB_DRIVER}

RUN apt-get update \
    && case "$STASIS_DB_DRIVER" in pgsql) apt-get install -y --no-install-recommends libpq-dev ;; esac \
    && apt-get install -y --no-install-recommends unzip \
    && docker-php-ext-install "pdo_$STASIS_DB_DRIVER" \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2.10.1 /usr/bin/composer /usr/local/bin/composer
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf

ENV COMPOSER_ALLOW_SUPERUSER=1

FROM runtime AS app

COPY . .
RUN --mount=type=cache,target=/root/.cache/composer \
    composer install --no-interaction --prefer-dist \
    && mkdir -p var \
    && chown -R www-data:www-data var

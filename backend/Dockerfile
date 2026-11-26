FROM php:8.5.13-apache-bookworm AS runtime

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip \
    && docker-php-ext-install pdo_pgsql \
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

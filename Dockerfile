# syntax=docker/dockerfile:1
ARG FRANKENPHP_IMAGE=dunglas/frankenphp:1-php8.5

FROM ${FRANKENPHP_IMAGE} AS base
WORKDIR /app
RUN install-php-extensions pdo_pgsql pdo_mysql intl opcache zip apcu
COPY --from=composer/composer:2-bin /composer /usr/bin/composer
COPY docker/php/app.ini $PHP_INI_DIR/conf.d/10-app.ini
ENV COMPOSER_ALLOW_SUPERUSER=1 SERVER_NAME=:80

FROM base AS dev
ENV APP_ENV=dev
RUN install-php-extensions pcov

FROM base AS prod
ENV APP_ENV=prod
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress
COPY . .
RUN composer dump-autoload --classmap-authoritative --no-dev \
    && composer run-script --no-dev post-install-cmd \
    && chmod +x bin/console

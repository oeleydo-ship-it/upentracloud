# Upentra Cloud — PHP 8.4 runtime (dev target used by compose.yaml; prod target added in phase 5)
FROM php:8.4-fpm AS base

ARG UID=1000
ARG GID=1000

COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql redis pcntl bcmath intl zip gd sockets opcache \
    && apt-get update && apt-get install -y --no-install-recommends git unzip default-mysql-client \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN groupmod -o -g ${GID} www-data && usermod -o -u ${UID} -g www-data www-data \
    && mkdir -p /var/www/.composer && chown -R www-data:www-data /var/www

WORKDIR /var/www/html

FROM base AS dev
COPY docker/php/php-dev.ini /usr/local/etc/php/conf.d/zz-upentra.ini
USER www-data

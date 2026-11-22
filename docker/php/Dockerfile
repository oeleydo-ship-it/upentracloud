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

# Dev image also carries Node 22 + pnpm: the Vite build calls `php artisan wayfinder:generate`.
FROM base AS dev
COPY --from=node:22-bookworm-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:22-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
    && ln -s /usr/local/lib/node_modules/corepack/dist/corepack.js /usr/local/bin/corepack \
    && corepack enable \
    && mkdir -p /var/www/.cache && chown -R www-data:www-data /var/www/.cache
COPY docker/php/php-dev.ini /usr/local/etc/php/conf.d/zz-upentra.ini
USER www-data

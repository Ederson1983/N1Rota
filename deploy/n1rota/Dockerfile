# Imagem de produção do N1Rota: PHP-FPM (API, worker e scheduler) e nginx (SPA + API na mesma origem).
# Build a partir da raiz do repositório: docker build -f deploy/n1rota/Dockerfile --target app .

# 1. SPA React (build estático)
FROM node:24-alpine AS spa
WORKDIR /build
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
RUN npm run build

# 2. Dependências PHP sem pacotes de desenvolvimento
FROM composer:2 AS vendor
WORKDIR /build
COPY backend/composer.json backend/composer.lock ./
# As extensões (pdo_pgsql, intl...) existem na imagem final, não neste estágio.
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs
COPY backend/ ./
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev --ignore-platform-reqs

# 3. PHP-FPM
FROM php:8.5-fpm-alpine AS app
# No PHP 8.5 o OPcache já faz parte do binário (não é extensão separada).
RUN apk add --no-cache icu-libs libpq libzip \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libpq-dev libzip-dev \
    && docker-php-ext-install -j"$(nproc)" bcmath intl pcntl pdo_pgsql pgsql zip \
    && apk del .build-deps
COPY deploy/n1rota/php/production.ini /usr/local/etc/php/conf.d/zz-n1rota.ini
COPY deploy/n1rota/php/www.conf /usr/local/etc/php-fpm.d/zz-n1rota.conf
WORKDIR /var/www/n1rota
COPY --from=vendor --chown=www-data:www-data /build ./
RUN rm -f .env && mkdir -p storage/logs storage/framework/{cache,sessions,views} bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data
HEALTHCHECK --interval=30s --timeout=5s --retries=3 CMD php -r "exit(@fsockopen('127.0.0.1', 9000) ? 0 : 1);"
EXPOSE 9000

# 4. nginx com o SPA e o public/ do Laravel (imagem sem root: usuário nginx, porta 8080)
FROM nginxinc/nginx-unprivileged:1.27-alpine AS web
COPY deploy/n1rota/nginx/n1rota.conf /etc/nginx/conf.d/default.conf
COPY --from=spa /build/dist /var/www/spa
COPY backend/public /var/www/n1rota/public

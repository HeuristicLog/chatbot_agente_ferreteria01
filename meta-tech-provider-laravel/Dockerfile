FROM php:8.3-cli-alpine

RUN apk add --no-cache git curl zip unzip libpq-dev oniguruma-dev openssl-dev \
    && docker-php-ext-install pdo pdo_pgsql mbstring

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# 1. Instalar esqueleto oficial de Laravel + Guzzle (SIN Redis: colas nativas en PostgreSQL)
WORKDIR /var/www/html
RUN composer create-project laravel/laravel . --no-interaction --prefer-dist \
    && composer require guzzlehttp/guzzle --no-interaction \
    && php artisan install:api --no-interaction \
    && rm -f database/migrations/*_create_personal_access_tokens_table.php

# 2. Copiar modulo Meta Tech Provider Multi-Empresa
COPY config/meta.php config/meta.php
COPY config/cors.php config/cors.php
COPY database/migrations/ database/migrations/
COPY database/seeders/ database/seeders/
COPY app/ app/
COPY resources/views/ resources/views/
COPY routes/api.php routes/api.php
COPY routes/web.php routes/web.php
COPY bootstrap/app.php bootstrap/app.php
RUN rm -f .env

EXPOSE 8000

FROM php:8.3-cli-alpine

RUN apk add --no-cache git curl zip unzip libpq-dev oniguruma-dev \
    && docker-php-ext-install pdo pdo_pgsql mbstring

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# 1. Instalar esqueleto oficial de Laravel (última versión estable sin vulnerabilidades) + predis + guzzle
WORKDIR /var/www/html
RUN composer create-project laravel/laravel . --no-interaction --prefer-dist \
    && composer require predis/predis guzzlehttp/guzzle --no-interaction \
    && php artisan install:api --no-interaction

# 2. Copiar nuestro modulo Meta Tech Provider encima del esqueleto Laravel
COPY config/meta.php config/meta.php
COPY database/migrations/ database/migrations/
COPY app/ app/
COPY resources/views/ resources/views/
COPY routes/api.php routes/api.php
COPY routes/web.php routes/web.php
RUN rm -f .env

EXPOSE 8000

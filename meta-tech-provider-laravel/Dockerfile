FROM php:8.3-cli-alpine

RUN apk add --no-cache git curl zip unzip libpq-dev oniguruma-dev \
    && docker-php-ext-install pdo pdo_pgsql mbstring

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
COPY composer.json ./
RUN composer install --no-dev --no-scripts --no-interaction || true

COPY . .
EXPOSE 8000

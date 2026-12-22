# syntax=docker/dockerfile:1.7
# ONE FACT — image de production (PHP-FPM) + image web (nginx) à partir du même dépôt.
#   docker build --target app -t onefact-app .
#   docker build --target web -t onefact-web .

# ---------- 1. dépendances Composer (sans dev) ----------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs

# ---------- 2. application PHP-FPM ----------
FROM php:8.4-fpm-alpine AS app
RUN apk add --no-cache icu-libs libzip libpng libjpeg-turbo freetype libpq tzdata \
    && apk add --no-cache --virtual .build icu-dev libzip-dev libpng-dev libjpeg-turbo-dev freetype-dev postgresql-dev $PHPIZE_DEPS \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" intl zip gd bcmath opcache pdo_pgsql \
    && apk del .build
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-onefact.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
ENV APP_ENV=prod APP_DEBUG=0 COMPOSER_ALLOW_SUPERUSER=1
COPY --from=vendor /app/vendor ./vendor
COPY . .
# Le cache est préchauffé avec des valeurs factices : aucune connexion à la base n'est ouverte pendant le build.
RUN set -eux; \
    export APP_SECRET=build-only DATABASE_URL='postgresql://build:build@db:5432/build?serverVersion=16&charset=utf8'; \
    composer dump-autoload --no-dev --optimize --classmap-authoritative --no-scripts; \
    php bin/console cache:warmup --env=prod; \
    mkdir -p var/log var/share var/imports var/proofs public/uploads/logos; \
    chown -R www-data:www-data var public/uploads
COPY docker/entrypoint.sh /usr/local/bin/onefact-entrypoint
COPY docker/scheduler.sh /usr/local/bin/onefact-scheduler
RUN chmod +x /usr/local/bin/onefact-entrypoint /usr/local/bin/onefact-scheduler
ENTRYPOINT ["onefact-entrypoint"]
CMD ["php-fpm"]

# ---------- 3. serveur web nginx (fichiers statiques + proxy FastCGI) ----------
FROM nginx:1.27-alpine AS web
COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=app /app/public /app/public

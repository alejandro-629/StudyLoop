# syntax=docker/dockerfile:1.7
#
# One image for every StudyLoop process on staging/production. The command
# chooses the role (see infra/docker/app/entrypoint.sh):
#   web        FrankenPHP serving public/ on :8000
#   horizon    queue workers (one supervisor per queue)
#   reverb     WebSocket server on :8080
#   predeploy  deploy:check, then migrations
#   scheduler  the Laravel scheduler (horizon:snapshot)
#   seed       demo seeders (staging only)
#
# docker build --build-arg VITE_REVERB_HOST=ws.staging.example.org -t studyloop:<sha> .

ARG PHP_IMAGE=dunglas/frankenphp:1.9-php8.4-bookworm
ARG NODE_IMAGE=node:22-bookworm-slim

FROM ${PHP_IMAGE} AS php-base
RUN install-php-extensions pdo_mysql redis pcntl bcmath intl zip opcache \
    && cp "$PHP_INI_DIR/php-production.ini" "$PHP_INI_DIR/php.ini"
COPY infra/docker/app/php.ini "$PHP_INI_DIR/conf.d/zz-studyloop.ini"
WORKDIR /app

FROM php-base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.loc[k] ./
COPY packages ./packages
# vendor/studyloop/scheduler is a symlink to packages/, which the final stage copies too.
RUN composer install --no-dev --no-interaction --no-progress \
    --prefer-dist --no-scripts --no-autoloader

FROM ${NODE_IMAGE} AS assets
WORKDIR /app
ARG VITE_REVERB_APP_KEY=""
ARG VITE_REVERB_HOST=""
ARG VITE_REVERB_PORT="443"
ARG VITE_REVERB_SCHEME="https"
ENV VITE_REVERB_APP_KEY=${VITE_REVERB_APP_KEY} \
    VITE_REVERB_HOST=${VITE_REVERB_HOST} \
    VITE_REVERB_PORT=${VITE_REVERB_PORT} \
    VITE_REVERB_SCHEME=${VITE_REVERB_SCHEME} \
    VITE_APP_NAME=StudyLoop
COPY package.json package-lock.jso[n] ./
RUN npm install --no-audit --no-fund
COPY vite.config.js ./
COPY resources ./resources
RUN npm run build

FROM php-base AS app
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && php artisan package:discover --ansi \
    && rm -rf tests node_modules .env /usr/bin/composer \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache /data/caddy /config/caddy
COPY --chmod=0755 infra/docker/app/entrypoint.sh /usr/local/bin/studyloop
USER www-data
ENV APP_ENV=staging \
    LOG_CHANNEL=json \
    SERVER_NAME=:8000
EXPOSE 8000 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s \
    CMD ["php", "-r", "exit(@file_get_contents('http://127.0.0.1:8000/health') === false ? 1 : 0);"]
ENTRYPOINT ["studyloop"]
CMD ["web"]

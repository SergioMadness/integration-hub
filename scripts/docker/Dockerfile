FROM composer:2@sha256:faffbcaa22e8687143d4d26d474105f78a9ab13cd2835e3292b52d2768d75e50 AS composer
FROM docker:28-cli@sha256:625d9431a9f54c5a2bc90f24f0e1c3d55b1349fd857dd85035f98c2c9acbdd4d AS docker-cli
FROM php:8.4-fpm@sha256:f3397667c5dbd19225fe1f4ba1e3485d4fdf840818d179423ccdc5e0b0ed35eb AS php
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev unzip \
    && docker-php-ext-install -j4 pdo_pgsql pcntl sockets bcmath \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && rm -rf /var/lib/apt/lists/*

FROM php AS dependencies
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html
COPY packages/ ./
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN --mount=type=cache,target=/root/.composer/cache \
    --mount=type=secret,id=composer_auth \
    if [ -f /run/secrets/composer_auth ]; then export COMPOSER_AUTH="$(cat /run/secrets/composer_auth)"; fi \
    && composer update --no-dev --no-install --no-interaction --no-scripts --no-progress \
    && composer install --no-dev --prefer-dist --no-interaction --no-scripts --no-progress

FROM node:22-bookworm-slim@sha256:48e4b67d85f87bd551df43704e24d252f56cc5f8e9718841aace50f19948f0f9 AS assets
WORKDIR /app
COPY app/package*.json app/.npmrc ./
RUN --mount=type=cache,target=/root/.npm npm ci
COPY app/vite.config.js ./
COPY app/resources ./resources
COPY --from=dependencies /var/www/html/vendor/laravel/framework/src/Illuminate/Pagination/resources/views ./vendor/laravel/framework/src/Illuminate/Pagination/resources/views
COPY --from=dependencies /var/www/html/vendor/professionalweb ./vendor/professionalweb
RUN npm run build

FROM node:22-bookworm-slim@sha256:48e4b67d85f87bd551df43704e24d252f56cc5f8e9718841aace50f19948f0f9 AS claude
ARG INSTALL_CLAUDE=no
RUN mkdir /tools && if [ "$INSTALL_CLAUDE" = yes ]; then \
      npm install --prefix /tmp/claude @anthropic-ai/claude-code@2.1.337 && \
      cp -L /tmp/claude/node_modules/.bin/claude /tools/claude && /tools/claude --version; \
    fi

FROM php AS application
WORKDIR /var/www/html
COPY --from=docker-cli /usr/local/bin/docker /usr/local/bin/docker
COPY --from=claude /tools/ /usr/local/bin/
COPY --from=dependencies /var/www/html/vendor ./vendor
COPY --from=dependencies /var/www/html/composer.* ./
COPY app/ ./
COPY --from=assets /app/public/build ./public/build
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/app/private storage/app/public storage/deployment \
    && php artisan package:discover --no-interaction \
    && chown -R www-data:www-data bootstrap/cache storage
USER www-data

FROM nginx:alpine@sha256:df221db836e1754089190208cee7eeda94f233197056426eda74a43ab1abeac2 AS gateway
COPY app/public /var/www/html/public
COPY --from=assets /app/public/build /var/www/html/public/build
COPY nginx.conf /etc/nginx/conf.d/default.conf

ARG PHP_IMAGE=php:8.5.13-fpm-trixie@sha256:d553ecd923f2c205b416b0823015d9dc1553ac6f45cc9eda534eccb5fa7fd1d9
ARG NODE_IMAGE=node:26.13.1-trixie@sha256:f8e5d4bb28fa55c74f1345166a082a10b7c68f22304350c1ce0d18358ae94996

FROM ${NODE_IMAGE} AS node

FROM ${PHP_IMAGE} AS composer
ARG COMPOSER_VERSION=2.11.3
ARG COMPOSER_SHA256=04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec
RUN curl -fsSL "https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar" -o /composer.phar \
    && echo "${COMPOSER_SHA256}  /composer.phar" | sha256sum -c - \
    && chmod +x /composer.phar

FROM ${PHP_IMAGE} AS base
ARG PHPREDIS_VERSION=6.3.0
ARG NGINX_VERSION=1.30.8-1~trixie
ARG NGINX_SIGNING_FPR=573BFD6B3D8FBC641079A6ABABF5BD827BD9BF62
ENV PORT=8080 \
    APP_ENV=production \
    LOG_CHANNEL=stderr
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl gnupg gettext-base supervisor unzip git \
        libpq-dev libicu-dev libsodium-dev \
    && docker-php-ext-install -j"$(nproc)" pcntl pdo_pgsql bcmath intl sodium \
    && pecl install "redis-${PHPREDIS_VERSION}" \
    && docker-php-ext-enable redis \
    && apt-get purge -y --auto-remove libpq-dev libicu-dev libsodium-dev \
    && apt-get install -y --no-install-recommends libpq5 libicu76 libsodium23 \
    && curl -fsSL https://nginx.org/keys/nginx_signing.key -o /tmp/nginx_signing.key \
    && gpg --show-keys --with-colons /tmp/nginx_signing.key | grep -q "^fpr:::::::::${NGINX_SIGNING_FPR}:" \
    && gpg --dearmor < /tmp/nginx_signing.key > /usr/share/keyrings/nginx-archive-keyring.gpg \
    && echo "deb [signed-by=/usr/share/keyrings/nginx-archive-keyring.gpg] https://nginx.org/packages/debian trixie nginx" > /etc/apt/sources.list.d/nginx.list \
    && printf 'Package: *\nPin: origin nginx.org\nPin: release o=nginx\nPin-Priority: 900\n' > /etc/apt/preferences.d/99nginx \
    && apt-get update \
    && apt-get install -y --no-install-recommends "nginx=${NGINX_VERSION}" \
    && rm -rf /var/lib/apt/lists/* /tmp/nginx_signing.key /etc/nginx/conf.d/default.conf \
    && rm -f /usr/local/etc/php-fpm.d/*.conf \
    && mkdir -p /run/php /usr/local/share/pixelforge /etc/nginx/templates \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php/fpm-global.conf docker/php/fpm-web.conf docker/php/fpm-webhook.conf /usr/local/etc/php-fpm.d/
COPY docker/php/pool-header.php /usr/local/share/pixelforge/pool-header.php
COPY docker/nginx/app.conf /etc/nginx/templates/app.conf
COPY docker/nginx/tunnel.conf /etc/nginx/conf.d/tunnel.conf
COPY docker/supervisord.conf /etc/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
WORKDIR /var/www/html
EXPOSE 8080 8081

FROM base AS vendor
COPY --from=composer /composer.phar /usr/local/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist
COPY . .
RUN composer install --no-dev --no-interaction --optimize-autoloader --prefer-dist

FROM base AS assets
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
COPY --from=vendor /var/www/html /var/www/html
RUN npm ci && npm run build && rm -rf node_modules

FROM base AS dev
ARG XDEBUG_VERSION=3.5.3
ENV APP_ENV=local \
    XDEBUG_MODE=coverage
RUN pecl install "xdebug-${XDEBUG_VERSION}" && docker-php-ext-enable xdebug
COPY --from=composer /composer.phar /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
COPY . .
RUN composer install --no-interaction --optimize-autoloader --prefer-dist \
    && npm ci && npm run build \
    && chown -R www-data:www-data storage bootstrap/cache
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]

FROM base AS production
COPY --from=assets --chown=www-data:www-data /var/www/html /var/www/html
RUN chown -R www-data:www-data storage bootstrap/cache
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]

# Portflow – ein Abbild für jede Rolle (web, queue, scheduler), Aufbau wie Cybertools
# Bauen:  docker build --build-arg APP_VERSION=0.1.0 -t ghcr.io/cyberzone24/portflow:0.1.0 .

# --- Frontend (Vue) ----------------------------------------------------------------------------
# Frontend ist plattformunabhängig: nativ auf dem Builder bauen, auch bei Multi-Arch
FROM --platform=$BUILDPLATFORM node:22-alpine AS frontend
WORKDIR /src/frontend
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
# API unter derselben Adresse wie die App – dasselbe Abbild passt für jede Domain
ENV VITE_API_URL=same-origin
RUN npm run build

# --- PHP-Laufzeit -------------------------------------------------------------------------------
FROM dunglas/frankenphp:1-php8.4 AS base
RUN install-php-extensions pdo_pgsql pgsql intl zip bcmath ldap opcache pcntl \
 && apt-get update && apt-get install -y --no-install-recommends postgresql-client \
 && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php.ini $PHP_INI_DIR/conf.d/zz-portflow.ini

# --- Abhängigkeiten (eigene Schicht, ändert sich selten) ----------------------------------------
FROM base AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

# --- Fertiges Abbild ----------------------------------------------------------------------------
FROM base
ARG APP_VERSION=dev
ARG APP_COMMIT=unknown
ENV PORTFLOW_VERSION=${APP_VERSION} \
    PORTFLOW_COMMIT=${APP_COMMIT} \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    SERVER_NAME=:80
WORKDIR /app
COPY --from=vendor /app/vendor ./vendor
COPY . .
COPY --from=frontend /src/frontend/dist ./frontend/dist
RUN composer dump-autoload --optimize --no-dev --classmap-authoritative \
 && mkdir -p storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && echo "${APP_VERSION}" > VERSION \
 && cp docker/Caddyfile /etc/frankenphp/Caddyfile \
 && chmod +x docker/entrypoint.sh \
 # ohne root laufen; Ports < 1024 trotzdem erlaubt
 && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
 && mkdir -p /config/psysh \
 && chown -R www-data:www-data storage bootstrap/cache /config /data/caddy
USER www-data
EXPOSE 80 443
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 CMD ["php", "/app/docker/healthcheck.php"]
ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["web"]

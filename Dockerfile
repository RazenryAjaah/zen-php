# ==============================================================================
# Zen PHP Framework (v10.0.0) — Multi-Stage Dockerfile (Dev & Production)
# Runtime: PHP 8.3 FPM + Nginx (companion container) | SQLite, MySQL, PgSQL, Redis
# ==============================================================================

# --- Stage 1: Base PHP 8.3 FPM with core extensions ---
FROM php:8.3-fpm-alpine AS base

WORKDIR /var/www/html

RUN apk add --no-cache \
    bash \
    curl \
    git \
    unzip \
    icu-dev \
    libzip-dev \
    oniguruma-dev \
    sqlite-dev \
    postgresql-dev \
    $PHPIZE_DEPS \
    && docker-php-ext-install -j$(nproc) \
        pdo \
        pdo_sqlite \
        pdo_mysql \
        pdo_pgsql \
        mbstring \
        zip \
        opcache \
        pcntl \
        intl \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS \
    && rm -rf /tmp/pear /var/cache/apk/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# --- Stage 2: Frontend Asset Builder (Vite + React 18 + TailwindCSS v4) ---
FROM node:20-alpine AS assets

WORKDIR /app
COPY package.json package-lock.json* ./
RUN if [ -f package-lock.json ]; then npm ci --no-audit --no-fund; else npm install --no-audit --no-fund; fi
COPY vite.config.js ./
COPY resources ./resources
RUN npm run build

# --- Stage 3: Development Image ---
FROM base AS dev

COPY docker/php/php.dev.ini /usr/local/etc/php/conf.d/99-zen.ini
COPY docker/entrypoint.sh /usr/local/bin/zen-entrypoint
RUN chmod +x /usr/local/bin/zen-entrypoint

ENTRYPOINT ["/usr/local/bin/zen-entrypoint"]
CMD ["php-fpm"]

# --- Stage 4: Production Image (Minimal, Hardened, OPcache Enabled) ---
FROM base AS prod

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr

COPY docker/php/php.prod.ini /usr/local/etc/php/conf.d/99-zen.ini
COPY docker/entrypoint.sh /usr/local/bin/zen-entrypoint
RUN chmod +x /usr/local/bin/zen-entrypoint

COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts

COPY . .
COPY --from=assets /app/public/build ./public/build

RUN mkdir -p storage/framework/cache storage/framework/queue storage/framework/views storage/logs storage/app public/uploads database \
    && php zen compile --no-vite \
    && chown -R www-data:www-data storage public/uploads database \
    && chmod -R 775 storage public/uploads database

USER www-data

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD php -r "exit(file_exists('/var/www/html/public/index.php') ? 0 : 1);"

ENTRYPOINT ["/usr/local/bin/zen-entrypoint"]
CMD ["php-fpm"]

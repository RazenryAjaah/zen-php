#!/usr/bin/env sh
set -e

cd /var/www/html

# Ensure runtime directories exist
mkdir -p storage/framework/cache storage/framework/queue storage/logs storage/app public/uploads database

# Auto-create .env from .env.example for beginner zero-config experience
if [ ! -f .env ] && [ -f .env.example ]; then
    cp .env.example .env
fi

# Install PHP dependencies automatically in dev container if vendor/ is missing
if [ ! -f vendor/autoload.php ] && command -v composer >/dev/null 2>&1; then
    echo "[Zen Docker] Installing Composer dependencies..."
    composer install --no-interaction --prefer-dist
fi

# Auto-generate APP_KEY if missing in .env
if [ -f .env ] && grep -qE '^APP_KEY=$' .env; then
    echo "[Zen Docker] Generating APP_KEY..."
    php zen key:generate || true
fi

# Ensure SQLite database file exists when using zero-config SQLite driver
DB_CONN="${DB_CONNECTION:-sqlite}"
if [ "$DB_CONN" = "sqlite" ] && [ ! -f database/database.sqlite ]; then
    touch database/database.sqlite
fi

# Optional automatic migrations on container start (set AUTO_MIGRATE=true)
if [ "${AUTO_MIGRATE:-false}" = "true" ]; then
    echo "[Zen Docker] Running database migrations..."
    php zen migrate || true
fi

exec "$@"

#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html

PORT="${PORT:-10000}"

# Bind Apache to Render's assigned PORT.
sed -ri "s/Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# Expose deployed Git commit in GET /api/v1/health when running on Render.
if [ -z "${APP_COMMIT:-}" ] && [ -n "${RENDER_GIT_COMMIT:-}" ]; then
    export APP_COMMIT="${RENDER_GIT_COMMIT}"
fi

mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache database

# Mode A (Zero-account SQLite): create the SQLite file automatically if needed.
DB_CONN="${DB_CONNECTION:-staging}"
STAGING_DRIVER="${STAGING_DB_CONNECTION:-sqlite}"

if [ "${DB_CONN}" = "sqlite" ]; then
    SQLITE_PATH="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
    mkdir -p "$(dirname "${SQLITE_PATH}")"
    touch "${SQLITE_PATH}"
elif [ "${DB_CONN}" = "staging" ] && [ "${STAGING_DRIVER}" = "sqlite" ]; then
    SQLITE_PATH="${STAGING_DB_DATABASE:-/var/www/html/database/porsca_staging.sqlite}"
    mkdir -p "$(dirname "${SQLITE_PATH}")"
    touch "${SQLITE_PATH}"
fi

php artisan config:clear --no-interaction
php artisan migrate --force --no-interaction

# Safe auto-seeding for BOTH modes:
# - SQLite fresh boot: seeds baseline products + admin automatically.
# - Persistent MySQL (TiDB Cloud / Aiven): seeds baseline ONLY when products table is empty,
#   and idempotently ensures the configured admin account exists without resetting passwords.
if [ "${AUTO_SEED:-true}" = "true" ]; then
    PRODUCT_COUNT="$(php -r '
        require "/var/www/html/vendor/autoload.php";
        $app = require "/var/www/html/bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo (int) App\Models\Product::query()->count();
    ')"

    if [ "${PRODUCT_COUNT}" = "0" ]; then
        echo "[render-entrypoint] Empty catalog detected; running DatabaseSeeder..."
        php artisan db:seed --force --no-interaction
    else
        echo "[render-entrypoint] Existing catalog detected (${PRODUCT_COUNT} products); ensuring AdminUserSeeder..."
        php artisan db:seed --class=AdminUserSeeder --force --no-interaction
    fi
fi

php artisan config:cache --no-interaction
php artisan route:cache --no-interaction

# Ensure Apache worker (www-data) owns SQLite files and writable Laravel dirs.
chown -R www-data:www-data storage bootstrap/cache database

exec apache2-foreground

#!/bin/sh
set -e
cd /var/www/html

# Clé d'application : générée une seule fois puis conservée dans le volume de données
if [ -z "$APP_KEY" ]; then
    if [ ! -f /var/www/data/app.key ]; then
        php -r 'echo "base64:".base64_encode(random_bytes(32));' > /var/www/data/app.key
    fi
    export APP_KEY="$(cat /var/www/data/app.key)"
fi

# Base SQLite (si DB_CONNECTION=sqlite)
if [ "$DB_CONNECTION" = "sqlite" ]; then
    touch "${DB_DATABASE:-/var/www/data/database.sqlite}"
fi

mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs storage/app/public
chown -R www-data:www-data storage bootstrap/cache public/uploads /var/www/data

php artisan storage:link 2>/dev/null || true
php artisan migrate --force
php artisan optimize
php artisan filament:optimize 2>/dev/null || true

exec "$@"

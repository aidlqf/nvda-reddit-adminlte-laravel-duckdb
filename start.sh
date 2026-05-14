#!/usr/bin/env sh
set -e

# Railway injects PORT. Laravel needs APP_KEY for encrypted cookies/sessions.
export APP_KEY="${APP_KEY:-base64:wZN3FliY+8H5wUi7ValdRtenJ9H+FTdl2+oNRvhuTNk=}"
export APP_ENV="${APP_ENV:-production}"
export APP_DEBUG="${APP_DEBUG:-false}"
export LOG_CHANNEL="${LOG_CHANNEL:-stderr}"
export PYTHON_BIN="${PYTHON_BIN:-/opt/py/bin/python}"

mkdir -p storage/app storage/logs storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache
chmod -R 775 storage bootstrap/cache || true

php artisan config:clear --no-ansi || true
php artisan route:clear --no-ansi || true

php artisan serve --host=0.0.0.0 --port="${PORT:-8080}"

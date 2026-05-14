FROM php:8.3-cli

ENV DEBIAN_FRONTEND=noninteractive \
    COMPOSER_ALLOW_SUPERUSER=1 \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    APP_KEY=base64:wZN3FliY+8H5wUi7ValdRtenJ9H+FTdl2+oNRvhuTNk=

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git unzip curl ca-certificates libzip-dev libonig-dev python3 python3-venv \
    && docker-php-ext-install mbstring zip pcntl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Railway builds in production mode. Composer runs Laravel's post-autoload script
# (`php artisan package:discover`) during `composer install`. Therefore Laravel's
# writable folders must exist before Composer executes any artisan command.
COPY . .

RUN mkdir -p \
        storage/app \
        storage/logs \
        storage/framework/cache \
        storage/framework/sessions \
        storage/framework/views \
        bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache \
    && composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader \
    && python3 -m venv /opt/py \
    && /opt/py/bin/pip install --no-cache-dir -r requirements.txt \
    && php artisan package:discover --ansi \
    && chmod +x start.sh

ENV PYTHON_BIN=/opt/py/bin/python \
    PYTHONUNBUFFERED=1

EXPOSE 8080
CMD ["sh", "start.sh"]

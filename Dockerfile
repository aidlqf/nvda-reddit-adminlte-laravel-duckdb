FROM php:8.3-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git unzip curl ca-certificates libzip-dev libonig-dev python3 python3-venv \
    && docker-php-ext-install mbstring zip pcntl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
ENV APP_KEY=base64:wZN3FliY+8H5wUi7ValdRtenJ9H+FTdl2+oNRvhuTNk=
COPY . .

RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader \
    && python3 -m venv /opt/py \
    && /opt/py/bin/pip install --no-cache-dir -r requirements.txt \
    && mkdir -p storage/app storage/logs storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

ENV PYTHON_BIN=/opt/py/bin/python \
    PYTHONUNBUFFERED=1 \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr

EXPOSE 8080
CMD ["sh", "start.sh"]

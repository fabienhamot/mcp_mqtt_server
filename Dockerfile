# syntax=docker/dockerfile:1

FROM php:8.3.37-fpm-bookworm AS base

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip curl libpq-dev libzip-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype-dev libonig-dev libicu-dev \
        librsvg2-bin fonts-dejavu-core fonts-noto-color-emoji \
        python3-venv libpangoft2-1.0-0 libharfbuzz-subset0 poppler-utils \
        $PHPIZE_DEPS \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install -j$(nproc) pdo_pgsql pgsql mbstring zip bcmath pcntl intl gd exif \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/*

# Conversion du HTML en images (le paquet Debian ajoute 650 Mo, celui-ci 160)
COPY docker/html/requirements.txt /opt/weasyprint/requirements.txt
RUN python3 -m venv /opt/weasyprint \
    && /opt/weasyprint/bin/pip install --no-cache-dir --no-deps --only-binary=:all: -r /opt/weasyprint/requirements.txt
COPY docker/html/render.py /opt/weasyprint/render.py

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-led.ini
COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

FROM base AS vendor

COPY composer.json composer.lock ./
RUN composer install \
        --no-dev \
        --no-scripts \
        --no-autoloader \
        --prefer-dist \
        --no-interaction

COPY . .
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev \
    && mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache \
    && php -r "file_exists('.env') || copy('.env.example', '.env');" \
    && php artisan key:generate --force --no-interaction \
    && php artisan package:discover --ansi \
    && php artisan filament:assets --no-interaction

FROM base AS production

ENV APP_ENV=production \
    APP_DEBUG=false

COPY --from=vendor --chown=www-data:www-data /var/www/html /var/www/html

RUN chmod -R ug+rwx storage bootstrap/cache \
    && chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]

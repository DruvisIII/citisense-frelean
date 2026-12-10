# Railway build for this service (frelean copy).
# Railway uses this file automatically when the service's Root Directory
# is this folder. PHP 8.3 + Apache, serving this folder from /app.
# Uploaded pictures go to /app/uploads: mount the service's Railway
# volume there so they survive redeploys.

# 1. PHP packages from composer.lock (exact versions, no dev packages)
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist \
        --optimize-autoloader --ignore-platform-reqs --no-scripts

# 2. Web server
FROM php:8.3-apache
RUN apt-get update \
 && apt-get install -y --no-install-recommends \
        libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev libzip-dev \
 && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
 && docker-php-ext-install -j"$(nproc)" gd mysqli pdo_mysql zip \
 && rm -rf /var/lib/apt/lists/* \
 && (a2dismod -f mpm_event mpm_worker >/dev/null 2>&1 || true) \
 && a2enmod mpm_prefork headers \
 && sed -ri 's#/var/www/html#/app#g' /etc/apache2/sites-available/000-default.conf

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-citisense.ini
COPY docker/apache.conf /etc/apache2/conf-enabled/zz-citisense.conf
COPY docker/start.sh /usr/local/bin/citisense-start
WORKDIR /app
COPY . /app
COPY --from=vendor /app/vendor /app/vendor
RUN chmod +x /usr/local/bin/citisense-start \
 && mkdir -p /app/uploads \
 && chown -R www-data:www-data /app

CMD ["citisense-start"]

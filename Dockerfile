FROM php:8.3-apache-bookworm

ENV DEBIAN_FRONTEND=noninteractive \
    APP_ENV=production \
    APP_DEMO_PUBLIC_ACCESS=1 \
    APP_DB_PATH=/var/data/system16.sqlite \
    APP_BUSY_TIMEOUT_MS=5000 \
    PORT=10000

RUN apt-get update \
    && apt-get install -y --no-install-recommends libsqlite3-dev libonig-dev unzip ca-certificates util-linux \
    && docker-php-ext-install pdo_sqlite bcmath mbstring \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www/retail-erp
COPY . /var/www/retail-erp

RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader \
    && cp deploy/render/000-default.conf /etc/apache2/sites-available/000-default.conf \
    && printf '\nServerName localhost\n' >> /etc/apache2/apache2.conf \
    && chmod +x deploy/render/entrypoint.sh \
    && mkdir -p /var/data var/log var/private/reports var/private/keys \
    && chown -R www-data:www-data /var/data var/log var/private

COPY deploy/render/entrypoint.sh /usr/local/bin/retail-erp-entrypoint
RUN chmod 0755 /usr/local/bin/retail-erp-entrypoint

EXPOSE 10000
ENTRYPOINT ["/usr/local/bin/retail-erp-entrypoint"]

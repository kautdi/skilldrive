FROM php:8.4-fpm-alpine
RUN grep '/main$' /etc/apk/repositories > /tmp/clouddrive-apk-repositories \
    && apk --repositories-file /tmp/clouddrive-apk-repositories add --no-cache libpq \
    && apk --repositories-file /tmp/clouddrive-apk-repositories add --no-cache --virtual .build-deps $PHPIZE_DEPS libpq-dev sqlite-dev \
    && docker-php-ext-install -j2 pdo_pgsql pcntl \
    && if ! php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'; then docker-php-ext-install pdo_sqlite; fi \
    && apk --repositories-file /tmp/clouddrive-apk-repositories del .build-deps \
    && rm -f /tmp/clouddrive-apk-repositories
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-autoloader --no-scripts
COPY . .
RUN composer dump-autoload --no-dev --optimize \
    && mkdir -p /var/lib/clouddrive-test \
    && chown -R www-data:www-data storage bootstrap/cache /var/lib/clouddrive-test
COPY php-clouddrive.ini /usr/local/etc/php/conf.d/90-cloud.ini

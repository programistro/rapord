FROM php:8.3-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev git unzip \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# php:*-cli ships no php.ini: without these, uploads above 2 MB never reach PHP.
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-rapord.ini

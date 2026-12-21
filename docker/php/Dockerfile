FROM php:8.3-fpm-bookworm

ARG UID=1000
ARG GID=1000

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libzip-dev libicu-dev nginx supervisor \
    && docker-php-ext-install pdo_mysql zip intl pcntl bcmath \
    && pecl install redis && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN groupadd -g ${GID} ghost && useradd -u ${UID} -g ${GID} -m -s /bin/bash ghost
USER ghost
WORKDIR /var/www/html

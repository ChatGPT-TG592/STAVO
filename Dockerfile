FROM php:8.4-apache-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libonig-dev \
        libpng-dev \
        libwebp-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" gd mbstring pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

COPY docker/apache-stavo.conf /etc/apache2/conf-available/stavo.conf
RUN a2enmod rewrite \
    && a2enconf stavo

WORKDIR /var/www/html
COPY --chown=root:root . /var/www/html/
RUN find /var/www/html -type d -exec chmod 0755 {} + \
    && find /var/www/html -type f -exec chmod 0644 {} +

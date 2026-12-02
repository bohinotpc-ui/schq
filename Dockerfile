FROM composer:2 AS composer
FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends libonig-dev unzip \
    && docker-php-ext-install pdo_mysql mbstring \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html
COPY composer.* ./
RUN composer install --no-dev --no-interaction --prefer-dist
COPY src/ src/
COPY public/ public/
COPY bin/ bin/
COPY tests/ tests/
RUN sed -i 's@DocumentRoot /var/www/html$@DocumentRoot /var/www/html/public@' /etc/apache2/sites-available/000-default.conf

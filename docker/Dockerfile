FROM php:8.3-fpm

# Instalacja rozszerzeń
RUN apt-get update && apt-get install -y \
    git curl zip unzip libpq-dev libonig-dev libzip-dev libicu-dev \
    && docker-php-ext-install pdo pdo_mysql intl \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www

# Skopiuj kod aplikacji
COPY . /var/www

# Instalacja zależności
RUN composer install --prefer-dist --no-interaction

CMD ["php-fpm"]

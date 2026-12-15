# Proteza API dla Apilo — obraz serwisu (web + worker na tym samym obrazie).
#
#   docker compose up -d --build     # web + worker + mysql (docker-compose.yml)
#
# Web:   Apache + mod_rewrite, docroot = public/ (front controller).
# Worker: php bin/proteza queue:work (osobny kontener, ten sam obraz).

FROM composer:2 AS deps
WORKDIR /app
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist \
    || composer update --no-dev --no-interaction --no-progress --prefer-dist
COPY . .

FROM php:8.3-apache

# Rozszerzenia: PDO/MySQL (storage), curl (transport panelu), mbstring (RFC2047).
RUN docker-php-ext-install pdo_mysql \
    && a2enmod rewrite headers \
    && { echo 'max_execution_time=120'; echo 'memory_limit=256M'; \
         echo 'display_errors=Off'; echo 'log_errors=On'; \
         echo 'error_log=/proc/self/fd/2'; } > /usr/local/etc/php/conf.d/proteza.ini \
    && sed -ri 's!/var/www/html!/var/www/html/public!g' \
         /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!AllowOverride None!AllowOverride All!g' \
         /etc/apache2/apache2.conf

WORKDIR /var/www/html
COPY --from=deps /app /var/www/html
RUN chown -R www-data:www-data /var/www/html

ENV PROTEZA_CONFIG=/var/www/html/config/proteza.docker.php
EXPOSE 80

# Domyślnie web; worker w compose nadaje własny command.
CMD ["apache2-foreground"]

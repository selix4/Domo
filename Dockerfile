# Domo - Container opzionale PHP 8.3 + Apache (SQLite + MySQL pronti all'uso)
FROM php:8.3-apache

# Installa librerie di sistema ed estensioni PHP richieste da Domo
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libsqlite3-dev \
        libzip-dev \
        libonig-dev \
        ca-certificates \
    && docker-php-ext-install -j$(nproc) \
        pdo \
        pdo_mysql \
        pdo_sqlite \
        mbstring \
        zip \
        fileinfo \
    && a2enmod rewrite headers expires \
    && rm -rf /var/lib/apt/lists/*

# Abilita .htaccess nella DocumentRoot
RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

# Configurazione PHP consigliata (sicurezza + upload allegati 5 MB)
RUN { \
    echo "expose_php = Off"; \
    echo "display_errors = Off"; \
    echo "log_errors = On"; \
    echo "upload_max_filesize = 8M"; \
    echo "post_max_size = 10M"; \
    echo "date.timezone = Europe/Rome"; \
} > /usr/local/etc/php/conf.d/domo.ini

WORKDIR /var/www/html
COPY . /var/www/html

# Assicura cartelle scrivibili e permessi sicuri per www-data
RUN mkdir -p /var/www/html/config /var/www/html/data /var/www/html/uploads /var/www/html/backups \
    && chown -R www-data:www-data /var/www/html/config /var/www/html/data /var/www/html/uploads /var/www/html/backups \
    && chmod 750 /var/www/html/config /var/www/html/data /var/www/html/uploads /var/www/html/backups

EXPOSE 80

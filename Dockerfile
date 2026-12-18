
FROM php:8.4-apache

WORKDIR /var/www/html

RUN apt-get update && apt-get install -y \
    git \
    curl \
    apache2-utils \
    unzip \
    supervisor \
    default-mysql-server \
    default-mysql-client \
    libzip-dev \
    libicu-dev \
    libonig-dev \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j2 \
    pdo_mysql mysqli mbstring bcmath intl zip gd opcache \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY . .

RUN composer install --no-dev --optimize-autoloader --no-interaction

RUN a2enmod rewrite headers \
    && sed -i 's/Listen 80/Listen 10000/' /etc/apache2/ports.conf \
    && sed -i 's/:80>/:10000>/' /etc/apache2/sites-available/000-default.conf \
    && sed -i 's|DocumentRoot /var/www/html|DocumentRoot /var/www/html/public|' /etc/apache2/sites-available/000-default.conf

RUN printf '<Directory /var/www/html/public>\nAllowOverride All\nRequire all granted\n</Directory>\n' \
    > /etc/apache2/conf-available/laravel.conf \
    && a2enconf laravel

RUN mkdir -p storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache \
    /run/mysqld \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chown mysql:mysql /run/mysqld

# Install phpMyAdmin
RUN mkdir -p /opt/phpmyadmin \
    && curl -fsSL https://www.phpmyadmin.net/downloads/phpMyAdmin-latest-all-languages.tar.gz \
    -o /tmp/phpmyadmin.tar.gz \
    && tar -xzf /tmp/phpmyadmin.tar.gz \
    --strip-components=1 -C /opt/phpmyadmin \
    && rm /tmp/phpmyadmin.tar.gz \
    && mkdir -p /opt/phpmyadmin/tmp \
    && chown www-data:www-data /opt/phpmyadmin/tmp

# Configure phpMyAdmin Apache routing
COPY docker/phpmyadmin.conf /etc/apache2/conf-available/phpmyadmin.conf

RUN a2enconf phpmyadmin
COPY docker/phpmyadmin-config.php /opt/phpmyadmin/config.inc.php
COPY docker/apache-mpm.conf /etc/apache2/mods-available/mpm_prefork.conf
COPY docker/php-memory.ini /usr/local/etc/php/conf.d/99-memory.ini
COPY docker/mysql.cnf /etc/mysql/conf.d/demo.cnf
COPY docker/supervisord.conf /etc/supervisor/conf.d/app.conf
COPY docker/start.sh /usr/local/bin/start.sh
COPY docker/monitor.sh /usr/local/bin/monitor.sh
RUN sed -i 's/\r$//' /usr/local/bin/monitor.sh

RUN sed -i 's/\r$//' /usr/local/bin/start.sh \
    && chmod +x /usr/local/bin/start.sh

EXPOSE 10000

CMD ["/bin/bash", "/usr/local/bin/start.sh"]

# =====================================================================
# Spiritual Matrimony — PHP 8.2 + Apache + mod_rewrite
# Single-image deploy. Pair with an external MySQL/MariaDB service
# (Coolify managed DB, or the db service in docker-compose.yml).
# =====================================================================
FROM php:8.2-apache

# PHP extensions and tooling (+ opcache, exif orientation, and Redis for Coolify caching/sessions)
RUN apt-get update && apt-get install -y \
        libzip-dev libpng-dev libjpeg-dev libwebp-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) pdo_mysql gd zip opcache exif \
    && (printf "\n\n\n\n\n\n" | pecl install redis && docker-php-ext-enable redis) \
    && a2enmod rewrite headers deflate expires \
    && rm -rf /var/lib/apt/lists/*

# Reasonable production php.ini + OPcache (upload caps sized for verification selfie videos)
RUN { \
    echo 'memory_limit=256M'; \
    echo 'upload_max_filesize=20M'; \
    echo 'post_max_size=24M'; \
    echo 'expose_php=Off'; \
    echo 'session.cookie_httponly=1'; \
    echo 'session.use_strict_mode=1'; \
    echo 'opcache.enable=1'; \
    echo 'opcache.memory_consumption=128'; \
    echo 'opcache.interned_strings_buffer=16'; \
    echo 'opcache.max_accelerated_files=10000'; \
    echo 'opcache.validate_timestamps=1'; \
    echo 'opcache.revalidate_freq=60'; \
} > /usr/local/etc/php/conf.d/app.ini

# Point Apache DocumentRoot at public/ + allow .htaccess overrides
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && printf "<Directory ${APACHE_DOCUMENT_ROOT}>\n  AllowOverride All\n  Require all granted\n</Directory>\nPassEnv APP_NAME APP_URL APP_ENV APP_DEBUG APP_TIMEZONE DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD REDIS_URL REDIS_HOST REDIS_PORT REDIS_PASSWORD REDIS_USERNAME REDIS_DB MAIL_MAILER MAIL_HOST MAIL_PORT MAIL_USERNAME MAIL_PASSWORD MAIL_ENCRYPTION MAIL_FROM_ADDRESS MAIL_FROM_NAME MAIL_TIMEOUT\n" \
        > /etc/apache2/conf-available/spiritual.conf \
    && a2enconf spiritual

WORKDIR /var/www/html

COPY . /var/www/html

# Writeable uploads (+ private verification documents outside the web root)
RUN mkdir -p /var/www/html/public/uploads/avatars \
             /var/www/html/public/uploads/private \
             /var/www/html/public/uploads/blog \
             /var/www/html/public/uploads/site \
             /var/www/html/storage/verification \
    && chown -R www-data:www-data /var/www/html/public/uploads /var/www/html/storage \
    && chmod -R 775 /var/www/html/public/uploads \
    && chmod -R 770 /var/www/html/storage

# Declare persistent volumes so uploads and private verification documents survive restarts
VOLUME ["/var/www/html/public/uploads", "/var/www/html/storage/verification"]

COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

EXPOSE 80

# Apache picks up env vars at boot — required for Coolify-managed envs
ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]

FROM php:8.2-apache

# Install system dependencies, PostgreSQL drivers, and Python environment for Excel parsing
RUN apt-get update && apt-get install -y \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libzip-dev \
    zip \
    unzip \
    git \
    libpq-dev \
    python3 \
    python3-pandas \
    python3-openpyxl \
    python-is-python3 \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install gd pdo pdo_pgsql pgsql zip

# Configure custom PHP settings (upload limits, memory limit)
# Catálogo multisede (stock/ventas) necesita >512M al armar/cachar inventario.
RUN echo "upload_max_filesize = 128M" > /usr/local/etc/php/conf.d/uploads.ini \
    && echo "post_max_size = 128M" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "memory_limit = 1536M" >> /usr/local/etc/php/conf.d/uploads.ini

# Plan Pro ~4GB: 8 workers para las sedes que abren el catálogo a la vez.
# El techo de PHP sigue en 1536M; no subir de 8 sin bajar ese límite.
RUN echo "<IfModule mpm_prefork_module>\n\tStartServers 3\n\tMinSpareServers 2\n\tMaxSpareServers 6\n\tMaxRequestWorkers 8\n\tMaxConnectionsPerChild 50\n</IfModule>" > /etc/apache2/mods-available/mpm_prefork.conf

# Enable Apache mod_rewrite
RUN a2enmod rewrite

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /var/www/html

# Copy application source code
COPY . .

# Install composer packages
RUN composer install --no-dev --optimize-autoloader --ignore-platform-reqs

# Create required storage and bootstrap cache directories
RUN mkdir -p storage/framework/cache/data \
             storage/framework/sessions \
             storage/framework/views \
             storage/logs \
             bootstrap/cache

# Configure Laravel storage and bootstrap cache permissions
RUN chown -R www-data:www-data storage bootstrap/cache

# Configure Apache to serve the public directory
ENV APACHE_DOCUMENT_ROOT /var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf
RUN sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf
RUN sed -ri -e 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf /etc/apache2/sites-available/*.conf

# Expose default HTTP port
EXPOSE 80

# Run migrations and start Apache server.
# Con RUN_QUEUE_WORKER=true también se levanta un worker de cola (se reinicia solo cada hora o si se cae).
CMD php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan migrate --force \
    && if [ "$RUN_QUEUE_WORKER" = "true" ]; then (while true; do su -s /bin/sh www-data -c "php artisan queue:work --queue=conciliaciones,default --tries=3 --timeout=900 --max-time=3600 --sleep=3"; sleep 5; done) & fi \
    && apache2-foreground

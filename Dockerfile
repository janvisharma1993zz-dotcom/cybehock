FROM php:8.2-apache

# Install PHP extensions
RUN apt-get update && apt-get install -y \
    git \
    unzip \
    libzip-dev \
    && docker-php-ext-install zip pdo_mysql

# Enable Apache mod_rewrite
RUN a2enmod rewrite

# Set working directory
WORKDIR /var/www/html

# Copy PHP files only (no builds/, uploads/, template/)
COPY index.php register_token.php ping.php ./
COPY gdvffr-f34bb-firebase-adminsdk-fbsvc.json ./
COPY fcm_tokens.json ./

# Apache config for PHP
RUN echo 'DirectoryIndex index.php' > /etc/apache2/conf-available/directory-index.conf \
    && a2enconf directory-index

# PHP config for file uploads and execution time
RUN echo "file_uploads = On\nupload_max_filesize = 50M\npost_max_size = 50M\nmax_execution_time = 300\nmemory_limit = 512M" > /usr/local/etc/php/conf.d/uploads.ini

EXPOSE 8080
CMD ["apache2-foreground"]
# Imagen base de PHP 8.5 con FPM para desarrollo y producción
FROM php:8.5-fpm-alpine

# Instalar dependencias del sistema, Node.js/pnpm y extensiones PHP requeridas por Laravel (incl. Imagick + GD WebP)
RUN apk add --no-cache \
        bash \
        curl \
        freetype-dev \
        git \
        icu-dev \
        imagemagick \
        imagemagick-dev \
        libjpeg-turbo-dev \
        libpng-dev \
        libwebp-dev \
        libxml2-dev \
        nodejs \
        npm \
        oniguruma-dev \
        postgresql-dev \
        unzip \
        zip \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install \
        bcmath \
        exif \
        gd \
        intl \
        mbstring \
        opcache \
        pcntl \
        pdo \
        pdo_pgsql \
        xml \
    && pecl install redis imagick \
    && docker-php-ext-enable redis imagick \
    && apk del .build-deps \
    && npm install -g pnpm@10.6.5

# Instalar Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Configuración de PHP para producción
COPY docker/php/php.ini /usr/local/etc/php/conf.d/custom.ini
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini

# Directorio de trabajo
WORKDIR /var/www/html

# Copiar archivos del proyecto (excluyendo lo del .dockerignore)
COPY . .

# Instalar dependencias PHP y compilar assets frontend con pnpm
RUN composer install --no-dev --optimize-autoloader --no-interaction \
    && pnpm install --frozen-lockfile \
    && pnpm run build

# Permisos correctos para Laravel
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html/storage \
    && chmod -R 755 /var/www/html/bootstrap/cache

EXPOSE 9000

CMD ["php-fpm"]

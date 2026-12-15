FROM php:8.4-fpm-bookworm

ARG user=servicequotes
ARG uid=1000
ARG gid=1000

RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    curl \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libpq-dev \
    libzip-dev \
    unzip \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_pgsql pgsql mbstring exif pcntl bcmath gd sockets zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN groupadd --gid "$gid" "$user" \
    && useradd --uid "$uid" --gid "$gid" --groups www-data --create-home "$user" \
    && mkdir -p "/home/$user/.composer" "/home/$user/.config/psysh" \
    && chown -R "$uid:$gid" "/home/$user"

WORKDIR /var/www

COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/service-quotes-entrypoint
COPY docker/php/custom.ini /usr/local/etc/php/conf.d/custom.ini

USER $user

ENTRYPOINT ["service-quotes-entrypoint"]
CMD ["php-fpm"]

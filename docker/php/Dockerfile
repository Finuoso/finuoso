# Kept on the same patch release as Dockerfile.prod's app stage.
FROM php:8.4.29-fpm

RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        unzip \
        libsqlite3-dev \
        libzip-dev \
        libpng-dev \
        libonig-dev \
        libxml2-dev \
        libicu-dev \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_sqlite \
        pdo_mysql \
        pcntl \
        bcmath \
        gd \
        zip \
        exif \
        intl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
# Room for a data restore's JSON export, as in production (see the file).
COPY docker/php/conf.d/uploads.ini /usr/local/etc/php/conf.d/uploads.ini

# Dev-only: run as a non-root user matching the host UID/GID, so anything the
# container creates on the bind mount (composer/artisan/test output, ad hoc
# `docker compose exec app ...` commands) is already host-owned instead of
# needing a chown afterward. Defaults match this project's host user; override
# with `docker compose build --build-arg UID=$(id -u) --build-arg GID=$(id -g)`
# if a future contributor's host account differs.
ARG UID=1000
ARG GID=1000
RUN groupadd -g ${GID} appuser \
    && useradd -m -u ${UID} -g ${GID} -s /bin/sh appuser

WORKDIR /var/www/html
RUN chown appuser:appuser /var/www/html

COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENV HOME=/home/appuser
USER appuser

ENTRYPOINT ["entrypoint.sh"]
CMD ["php-fpm"]

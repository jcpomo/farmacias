# syntax=docker/dockerfile:1.7
# Imagen de la API de Gesfar (spec del hito 7, §3.2): FrankenPHP 1.13 con PHP 8.4 en modo clásico (sin worker
# persistente). La misma imagen sirve para api, migrate, worker y scheduler (cambia el comando). Las variables llegan en
# ejecución: las cachés de Laravel se generan al arrancar (docker/entrypoint.sh), nunca en el build.

FROM dunglas/frankenphp:1.13-php8.4-trixie AS base

# fileinfo viene compilada con la libmagic de PHP; la CI comprueba que detecta DOCX, XLSX, ODT y ODS (check-mimes.php).
# age cifra las exportaciones de clientes (gesfar:export-tenant).
RUN install-php-extensions pdo_mysql intl gd zip bcmath pcntl exif opcache \
 && apt-get update \
 && apt-get install -y --no-install-recommends age \
 && rm -rf /var/lib/apt/lists/* \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-gesfar.ini"
WORKDIR /app

FROM base AS vendor
COPY --from=composer:2.10 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

FROM base AS app
COPY --from=composer:2.10 /usr/bin/composer /usr/bin/composer
COPY --from=vendor /app/vendor ./vendor
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-interaction \
 && rm /usr/bin/composer \
 && mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views \
    storage/logs bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache /data /config
COPY docker/Caddyfile /etc/frankenphp/Caddyfile
COPY --chmod=0755 docker/entrypoint.sh /usr/local/bin/gesfar-entrypoint

USER www-data
# Versión desplegada (hito 8, §4.1): docker.yml pasa el SHA del commit; va en los avisos de errores (APP_RELEASE).
# La pone la imagen, no el compose (check-env.sh lo comprueba).
ARG GIT_SHA=""
ENV APP_RELEASE=$GIT_SHA
ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr
EXPOSE 8080
# La imagen base trae un HEALTHCHECK contra la API de administración de Caddy (desactivada aquí). La comprobación de
# salud de api la declara el compose sobre /up; worker, scheduler y migrate no sirven HTTP.
HEALTHCHECK NONE
ENTRYPOINT ["gesfar-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]

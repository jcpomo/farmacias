#!/bin/sh
# Arranque de todos los contenedores de la API (api, migrate, worker, scheduler): las cachés se generan aquí porque
# dependen de las variables de entorno, que no existen al construir la imagen.
set -eu

php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan event:cache --no-interaction
php artisan view:cache --no-interaction

exec "$@"

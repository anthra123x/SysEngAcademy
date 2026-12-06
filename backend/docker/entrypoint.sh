#!/bin/sh
set -e

echo "=== Arrancando SysEng Academy Laravel Backend (Nginx + PHP-FPM) ==="

PORT=${PORT:-8000}
echo "Configurando puerto Nginx en $PORT..."
sed -i "s/PORT_PLACEHOLDER/$PORT/g" /etc/nginx/http.d/default.conf

mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

if [ "$APP_ENV" = "production" ]; then
    echo "Optimizando configuración, rutas y vistas..."
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
fi

# php-fpm ejecuta workers bajo www-data; asegurar permisos después de cachear como root
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache

# Las migraciones en despliegue deben ejecutarse en preDeployCommand / release phase.
# Solo se ejecutan en arranque si se habilita explícitamente RUN_MIGRATIONS_ON_BOOT=true.
if [ "${RUN_MIGRATIONS_ON_BOOT:-false}" = "true" ]; then
    echo "Ejecutando migraciones explícitas de arranque..."
    php artisan migrate --force
fi

echo "Iniciando Nginx, PHP-FPM y procesos configurados en puerto $PORT..."
exec "$@"

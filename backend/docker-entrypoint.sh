#!/bin/sh
set -e

echo "=== Arrancando SysEng Academy Laravel Backend ==="

# Asegurar permisos correctos en carpetas de almacenamiento y caché
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
chmod -R 775 storage bootstrap/cache

# Optimización de arranque en producción
if [ "$APP_ENV" = "production" ]; then
    echo "Optimizando configuración, rutas y vistas..."
    php artisan config:cache || true
    php artisan route:cache || true
    php artisan view:cache || true
fi

# Asegurar permisos correctos para workers php-fpm (www-data)
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache

if [ "${RUN_MIGRATIONS_ON_BOOT:-false}" = "true" ]; then
    echo "Ejecutando migraciones de base de datos..."
    php artisan migrate --force
fi

echo "Iniciando servidor web en el puerto ${PORT:-8000}..."
exec "$@"

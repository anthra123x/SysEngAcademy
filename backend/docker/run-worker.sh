#!/bin/sh
set -e

if [ "${ENABLE_WORKERS:-false}" = "true" ]; then
    echo "Iniciando worker de colas Laravel..."
    exec php /app/artisan queue:work --sleep=3 --tries=3 --max-time=3600
fi

echo "Queue worker deshabilitado (ENABLE_WORKERS != true); permaneciendo en espera pasiva."
while true; do sleep 3600; done

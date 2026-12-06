#!/bin/sh
set -e

if [ "${ENABLE_WORKERS:-false}" = "true" ]; then
    echo "Iniciando scheduler Laravel..."
    exec php /app/artisan schedule:work
fi

echo "Scheduler deshabilitado (ENABLE_WORKERS != true); permaneciendo en espera pasiva."
while true; do sleep 3600; done

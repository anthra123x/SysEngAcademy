<?php

namespace App\Support;

use RuntimeException;

final class DatabaseSafetyGuard
{
    private const LOCAL_HOSTS = [
        '127.0.0.1',
        'localhost',
        '::1',
        'postgres',
        'postgresql',
        'db',
    ];

    /**
     * Determina si la configuración apunta a un host remoto o de producción.
     */
    public static function isRemoteDatabase(string $connection, ?string $host, ?string $database, ?string $url): bool
    {
        if ($connection === 'sqlite') {
            return false;
        }

        $resolvedHost = strtolower(trim((string) $host));
        $resolvedDb = strtolower(trim((string) $database));
        $resolvedUrl = strtolower(trim((string) $url));

        if ($resolvedUrl !== '') {
            $parsedHost = strtolower((string) parse_url($resolvedUrl, PHP_URL_HOST));
            if ($parsedHost !== '') {
                $resolvedHost = $parsedHost;
            }
            if (str_contains($resolvedUrl, 'neon.tech') || str_contains($resolvedUrl, 'render.com')) {
                return true;
            }
        }

        if ($resolvedHost !== '' && !in_array($resolvedHost, self::LOCAL_HOSTS, true)) {
            return true;
        }

        if (str_contains($resolvedHost, 'neon.tech') || str_contains($resolvedHost, 'pooler.') || str_contains($resolvedHost, 'render.com')) {
            return true;
        }

        if ($resolvedHost === '' && $resolvedUrl === '') {
            return true;
        }

        if ($resolvedDb === 'neondb') {
            return true;
        }

        return false;
    }

    /**
     * Aborta inmediatamente si el entorno local o testing apunta a producción.
     */
    public static function assertSafeForNonProduction(string $environment, ?string $context = null): void
    {
        if (!in_array($environment, ['local', 'testing'], true)) {
            return;
        }

        if (filter_var((string) env('ALLOW_REMOTE_DB_IN_LOCAL', false), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $connection = (string) config('database.default', 'pgsql');
        $connConfig = (array) config("database.connections.{$connection}", []);

        $host = $connConfig['host'] ?? null;
        $database = $connConfig['database'] ?? null;
        $url = $connConfig['url'] ?? null;

        if (self::isRemoteDatabase($connection, is_string($host) ? $host : null, is_string($database) ? $database : null, is_string($url) ? $url : null)) {
            $label = $context ? " ({$context})" : '';
            throw new RuntimeException(
                "Bloqueo de seguridad{$label}: el entorno '{$environment}' apunta a una base de datos remota o de producción "
                . "(host='{$host}', db='{$database}'). Configura PostgreSQL local en .env / phpunit.xml antes de continuar."
            );
        }

        if ($environment === 'testing' && $connection !== 'sqlite') {
            $dbLower = strtolower((string) $database);
            if (!str_contains($dbLower, 'test')) {
                throw new RuntimeException(
                    "Bloqueo de seguridad: el entorno 'testing' debe usar una base de datos dedicada de pruebas (actual: '{$database}')."
                );
            }
        }
    }
}

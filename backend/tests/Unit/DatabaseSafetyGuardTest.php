<?php

namespace Tests\Unit;

use App\Support\DatabaseSafetyGuard;
use RuntimeException;
use Tests\TestCase;

class DatabaseSafetyGuardTest extends TestCase
{
    public function test_detects_remote_neon_and_render_databases(): void
    {
        $this->assertTrue(DatabaseSafetyGuard::isRemoteDatabase(
            'pgsql',
            'ep-bitter-fog-b5ngref9-pooler.c-7.us-east-2.aws.neon.tech',
            'neondb',
            null
        ));

        $this->assertTrue(DatabaseSafetyGuard::isRemoteDatabase(
            'pgsql',
            '127.0.0.1',
            'neondb',
            null
        ));

        $this->assertTrue(DatabaseSafetyGuard::isRemoteDatabase(
            'pgsql',
            '127.0.0.1',
            'syseng_academy_test',
            'postgres://user:pass@ep-remote.us-east-2.aws.neon.tech/neondb'
        ));
    }

    public function test_allows_local_postgresql_test_database(): void
    {
        $this->assertFalse(DatabaseSafetyGuard::isRemoteDatabase(
            'pgsql',
            '127.0.0.1',
            'syseng_academy_test',
            null
        ));

        $this->assertFalse(DatabaseSafetyGuard::isRemoteDatabase(
            'pgsql',
            'postgres',
            'syseng_academy_test',
            null
        ));
    }

    public function test_blocks_testing_environment_against_non_test_or_remote_database(): void
    {
        config([
            'database.default' => 'pgsql',
            'database.connections.pgsql.host' => '127.0.0.1',
            'database.connections.pgsql.database' => 'syseng_academy',
        ]);

        $this->expectException(RuntimeException::class);
        DatabaseSafetyGuard::assertSafeForNonProduction('testing', 'unit_test');
    }
}

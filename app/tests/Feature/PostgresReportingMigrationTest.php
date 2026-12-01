<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgresReportingMigrationTest extends TestCase
{
    public function test_actual_migration_is_a_no_op_on_sqlite_even_without_reporting_credentials(): void
    {
        config([
            'database.default' => 'reporting_migration_sqlite',
            'database.connections.reporting_migration_sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'analytics.reporting.role' => '',
            'analytics.reporting.password' => '',
            'analytics.reporting.excluded_tables' => ['users', 'activity_log', 'chat_history'],
        ]);
        $connection = DB::connection('reporting_migration_sqlite');
        $connection->enableQueryLog();
        $migration = require database_path('migrations/2026_11_21_120000_create_analytics_postgres_reporting_role.php');

        try {
            $migration->up();
            $migration->down();

            $this->assertSame([], $connection->getQueryLog());
            $this->assertInstanceOf(\Closure::class, $connection->getRawPdo(), 'A non-PostgreSQL migration must not open a database connection.');
        } finally {
            DB::purge('reporting_migration_sqlite');
        }
    }
}

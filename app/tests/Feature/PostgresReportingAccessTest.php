<?php

namespace Tests\Feature;

use App\Domain\Analytics\Drivers\PostgresDriver;
use App\Domain\Analytics\PostgresReportingAccess;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Opt-in tests against a disposable PostgreSQL server. Each test creates its own
 * database; the application's configured database is never migrated or changed.
 */
class PostgresReportingAccessTest extends TestCase
{
    private ?Connection $admin = null;

    private ?Connection $database = null;

    private ?string $databaseName = null;

    private ?string $role = null;

    private array $connectionNames = [];

    private const READER_PASSWORD = 'Reporting-test-only-password-81';

    protected function setUp(): void
    {
        parent::setUp();

        if (! getenv('ANALYTICS_PG_TEST_HOST')) {
            $this->markTestSkipped('Set ANALYTICS_PG_TEST_HOST to an isolated PostgreSQL test server.');
        }

        $this->assertContains('pgsql', \PDO::getAvailableDrivers(), 'The integration tests require pdo_pgsql.');

        $suffix = bin2hex(random_bytes(8));
        $this->databaseName = 'analytics_reporting_test_'.$suffix;
        $this->role = 'analytics_test_reader_'.$suffix;
        $configuration = [
            'driver' => 'pgsql',
            'host' => getenv('ANALYTICS_PG_TEST_HOST'),
            'port' => getenv('ANALYTICS_PG_TEST_PORT') ?: 5432,
            'database' => getenv('ANALYTICS_PG_TEST_DATABASE') ?: 'postgres',
            'username' => getenv('ANALYTICS_PG_TEST_USERNAME') ?: 'postgres',
            'password' => getenv('ANALYTICS_PG_TEST_PASSWORD') ?: '',
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ];

        $this->admin = $this->connect('reporting_admin_'.$suffix, $configuration);
        // Failure to connect after explicitly opting in is a test failure.
        $this->admin->getPdo();
        $this->admin->statement('CREATE DATABASE '.$this->quote($this->databaseName));
        $this->database = $this->connect('reporting_fixture_'.$suffix, [
            ...$configuration,
            'database' => $this->databaseName,
        ]);

        foreach (['users', 'activity_log', 'chat_history', 'orders'] as $table) {
            $this->database->statement('CREATE TABLE public.'.$this->quote($table).' (id integer PRIMARY KEY, payload text)');
            $this->database->insert('INSERT INTO public.'.$this->quote($table)." VALUES (1, 'fixture')");
        }
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->connectionNames as $name) {
                if ($name !== $this->admin?->getName()) {
                    DB::purge($name);
                }
            }

            if ($this->admin && $this->databaseName) {
                // Guard every destructive cleanup target before issuing DDL.
                if (! preg_match('/^analytics_reporting_test_[a-f0-9]{16}$/D', $this->databaseName)) {
                    throw new RuntimeException('Refusing to clean an unexpected integration database.');
                }
                $this->admin->statement('DROP DATABASE IF EXISTS '.$this->quote($this->databaseName).' WITH (FORCE)');
            }

            if ($this->admin && $this->role) {
                if (! preg_match('/^analytics_test_reader_[a-f0-9]{16}$/D', $this->role)) {
                    throw new RuntimeException('Refusing to clean an unexpected integration role.');
                }
                // All role dependencies were confined to the dropped fixture DB.
                $this->admin->statement('DROP ROLE IF EXISTS '.$this->quote($this->role));
            }
        } finally {
            foreach ($this->connectionNames as $name) {
                DB::purge($name);
            }
            parent::tearDown();
        }
    }

    private function connect(string $name, array $configuration): Connection
    {
        config(['database.connections.'.$name => $configuration]);
        $this->connectionNames[] = $name;

        return DB::connection($name);
    }

    private function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private function provision(array $excluded = ['users', 'activity_log', 'chat_history']): void
    {
        app(PostgresReportingAccess::class)->provision(
            $this->database,
            $this->role,
            self::READER_PASSWORD,
            $excluded,
        );
    }

    private function reader(): Connection
    {
        return $this->connect('reporting_reader_'.bin2hex(random_bytes(8)), [
            ...$this->database->getConfig(),
            'username' => $this->role,
            'password' => self::READER_PASSWORD,
        ]);
    }

    private function assertDenied(Connection $connection, string $sql): void
    {
        try {
            $connection->select($sql);
            $this->fail('The reporting role unexpectedly executed: '.$sql);
        } catch (QueryException $exception) {
            $this->assertSame('42501', (string) $exception->getCode(), $exception->getMessage());
        }
    }

    private function assertRoleAbsent(): void
    {
        $this->assertNull($this->admin->selectOne('SELECT rolname FROM pg_roles WHERE rolname = ?', [$this->role]));
    }

    private function assertProvisionRejected(string $expectedReason, string $expectedObject, array $excluded = ['users', 'activity_log', 'chat_history']): void
    {
        try {
            $this->provision($excluded);
            $this->fail('An unsafe reporting role was provisioned.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($expectedReason, $exception->getMessage());
            $this->assertStringContainsString('['.$expectedObject.']', $exception->getMessage());
            $this->assertRoleAbsent();
        }
    }

    public function test_catalog_omits_foreign_keys_to_blocked_tables_and_preserves_allowed_relations(): void
    {
        $this->database->statement('CREATE TABLE public.sessions (id integer PRIMARY KEY)');
        $this->database->statement('CREATE TABLE public.allowed_customers (id integer PRIMARY KEY)');
        $this->database->statement('ALTER TABLE public.orders ADD COLUMN user_id integer REFERENCES public.users(id), ADD COLUMN customer_id integer REFERENCES public.allowed_customers(id)');
        $this->provision(['users', 'sessions']);

        $driver = new PostgresDriver([
            ...$this->database->getConfig(),
            'username' => $this->role,
            'password' => self::READER_PASSWORD,
        ]);
        $catalog = $driver->catalog();
        $tables = array_column($catalog, 'key');
        $this->assertNotContains('public.users', $tables);
        $this->assertNotContains('public.sessions', $tables);
        $this->assertContains('public.allowed_customers', $tables);

        $orders = collect($catalog)->firstWhere('key', 'public.orders');
        $this->assertNotNull($orders);
        $fields = collect($orders['fields'])->keyBy('key');
        $this->assertNull($fields['user_id']['relation']);
        $this->assertSame(['table' => 'public.allowed_customers', 'field' => 'id'], $fields['customer_id']['relation']);
        $this->assertTrue($fields['id']['primary']);
        $this->assertFalse($fields['customer_id']['primary']);
    }

    public function test_reader_can_log_in_and_read_allowed_tables_but_not_blocked_data_or_write(): void
    {
        $this->database->statement('CREATE SEQUENCE public.order_numbers');
        $this->provision();
        $reader = $this->reader();

        $this->assertSame($this->role, $reader->selectOne('SELECT current_user AS name')->name);
        $this->assertSame('fixture', $reader->selectOne('SELECT payload FROM public.orders WHERE id = 1')->payload);
        foreach (['users', 'activity_log', 'chat_history'] as $table) {
            $this->assertDenied($reader, 'SELECT * FROM public.'.$this->quote($table));
        }
        foreach ([
            "INSERT INTO public.orders VALUES (2, 'write')",
            "UPDATE public.orders SET payload = 'write'",
            'DELETE FROM public.orders',
            'TRUNCATE public.orders',
            "SELECT nextval('public.order_numbers')",
            'CREATE TABLE public.forbidden (id integer)',
        ] as $sql) {
            $this->assertDenied($reader, $sql);
        }

        $attributes = $this->admin->selectOne(
            'SELECT rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls, rolinherit FROM pg_roles WHERE rolname = ?',
            [$this->role],
        );
        foreach ((array) $attributes as $enabled) {
            $this->assertFalse($enabled);
        }
        $this->assertSame([], $this->admin->select('SELECT roleid FROM pg_auth_members WHERE member = (SELECT oid FROM pg_roles WHERE rolname = ?)', [$this->role]));
        $this->assertSame(1, (int) $this->database->selectOne('SELECT count(*) AS total FROM public.orders')->total);
    }

    public function test_basename_and_qualified_exclusions_cover_schemas_and_quoted_identifiers(): void
    {
        $this->database->statement('CREATE SCHEMA audit');
        $this->database->statement('CREATE TABLE audit.users (id integer)');
        $this->database->statement('CREATE TABLE audit.chat_history (id integer)');
        $this->database->statement('CREATE TABLE public."Odd ""Name" (id integer)');
        $this->database->statement('CREATE TABLE audit."Order ""Archive" (id integer)');
        $this->provision(['users', 'activity_log', 'audit.chat_history', 'Odd "Name']);
        $reader = $this->reader();

        foreach (['public.users', 'audit.users', 'public.activity_log', 'audit.chat_history', 'public."Odd ""Name"'] as $table) {
            $this->assertDenied($reader, 'SELECT * FROM '.$table);
        }
        $this->assertCount(1, $reader->select('SELECT * FROM public.chat_history'));
        $this->assertSame([], $reader->select('SELECT * FROM audit."Order ""Archive"'));
    }

    public function test_excluded_partition_and_inheritance_children_block_the_entire_family(): void
    {
        $this->database->statement('CREATE SCHEMA audit');
        $this->database->statement('CREATE TABLE public.partitioned_events (id integer) PARTITION BY RANGE (id)');
        $this->database->statement('CREATE TABLE audit.sensitive_events PARTITION OF public.partitioned_events FOR VALUES FROM (0) TO (10)');
        $this->database->statement('CREATE TABLE public.other_events PARTITION OF public.partitioned_events FOR VALUES FROM (10) TO (20)');
        $this->database->statement('CREATE TABLE public.inherited_events (id integer)');
        $this->database->statement('CREATE TABLE audit.sensitive_child () INHERITS (public.inherited_events)');
        $this->database->statement('CREATE TABLE public.other_child () INHERITS (public.inherited_events)');
        $this->provision(['users', 'activity_log', 'chat_history', 'sensitive_events', 'sensitive_child']);
        $reader = $this->reader();

        foreach (['public.partitioned_events', 'audit.sensitive_events', 'public.other_events', 'public.inherited_events', 'audit.sensitive_child', 'public.other_child'] as $table) {
            $this->assertDenied($reader, 'SELECT * FROM '.$table);
        }
        $this->assertCount(1, $reader->select('SELECT * FROM public.orders'));
    }

    public function test_views_materialized_views_and_future_tables_are_not_automatically_readable(): void
    {
        $this->database->statement('CREATE VIEW public.user_export AS SELECT * FROM public.users');
        $this->database->statement('CREATE MATERIALIZED VIEW public.user_snapshot AS SELECT * FROM public.users');
        $this->database->statement('CREATE FOREIGN DATA WRAPPER reporting_fixture_wrapper');
        $this->database->statement('CREATE SERVER reporting_fixture_server FOREIGN DATA WRAPPER reporting_fixture_wrapper');
        $this->database->statement('CREATE FOREIGN TABLE public.foreign_users (id integer) SERVER reporting_fixture_server');
        $this->provision();
        $this->database->statement('CREATE TABLE public.future_orders (id integer)');
        $reader = $this->reader();

        $this->assertFalse($this->database->selectOne("SELECT has_table_privilege(?, 'public.foreign_users', 'SELECT') AS readable", [$this->role])->readable);
        foreach (['public.user_export', 'public.user_snapshot', 'public.future_orders'] as $table) {
            $this->assertDenied($reader, 'SELECT * FROM '.$table);
        }
    }

    public function test_public_select_on_a_blocked_table_aborts_without_revoking_other_accounts(): void
    {
        $this->database->statement('GRANT SELECT ON public.users TO PUBLIC');
        $this->assertProvisionRejected('read access to an excluded table', 'public.users');
        $this->assertTrue($this->database->selectOne("SELECT has_table_privilege('public.users', 'SELECT') AS readable")->readable);
        $acl = $this->database->select("SELECT privilege_type FROM information_schema.table_privileges WHERE table_schema = 'public' AND table_name = 'users' AND grantee = 'PUBLIC'");
        $this->assertContains('SELECT', array_column($acl, 'privilege_type'));
    }

    public function test_public_select_on_one_blocked_column_also_aborts(): void
    {
        $this->database->statement('GRANT SELECT (payload) ON public.chat_history TO PUBLIC');
        $this->assertProvisionRejected('read access to an excluded table', 'public.chat_history');
        $this->assertNotEmpty($this->database->select("SELECT privilege_type FROM information_schema.column_privileges WHERE table_schema = 'public' AND table_name = 'chat_history' AND column_name = 'payload' AND grantee = 'PUBLIC' AND privilege_type = 'SELECT'"));
    }

    public function test_public_write_permissions_on_an_allowed_table_abort(): void
    {
        $this->database->statement('GRANT INSERT ON public.orders TO PUBLIC');
        $this->assertProvisionRejected('non-read-only access', 'public.orders');
        $this->assertNotEmpty($this->database->select("SELECT privilege_type FROM information_schema.table_privileges WHERE table_schema = 'public' AND table_name = 'orders' AND grantee = 'PUBLIC' AND privilege_type = 'INSERT'"));
    }

    public function test_public_column_write_permissions_on_an_allowed_table_abort(): void
    {
        $this->database->statement('GRANT UPDATE (payload) ON public.orders TO PUBLIC');
        $this->assertProvisionRejected('non-read-only access', 'public.orders');
        $this->assertNotEmpty($this->database->select("SELECT privilege_type FROM information_schema.column_privileges WHERE table_schema = 'public' AND table_name = 'orders' AND column_name = 'payload' AND grantee = 'PUBLIC' AND privilege_type = 'UPDATE'"));
    }

    public function test_public_readable_view_of_blocked_data_aborts(): void
    {
        $this->database->statement('CREATE VIEW public.public_user_export AS SELECT * FROM public.users');
        $this->database->statement('GRANT SELECT ON public.public_user_export TO PUBLIC');
        $this->assertProvisionRejected('PUBLIC access to a view', 'public.public_user_export');
    }

    public function test_public_security_definer_function_aborts_but_revoked_execution_is_safe(): void
    {
        $this->database->statement("CREATE FUNCTION public.export_users() RETURNS SETOF public.users LANGUAGE sql SECURITY DEFINER AS 'SELECT * FROM public.users'");
        $this->assertProvisionRejected('PUBLIC access to a SECURITY DEFINER routine', 'public.export_users()');

        $this->database->statement('REVOKE EXECUTE ON FUNCTION public.export_users() FROM PUBLIC');
        $this->provision();
        $this->assertDenied($this->reader(), 'SELECT * FROM public.export_users()');
    }

    public function test_public_create_on_a_schema_aborts_without_changing_public_privileges(): void
    {
        $this->database->statement('GRANT CREATE ON SCHEMA public TO PUBLIC');
        $this->assertProvisionRejected('PUBLIC CREATE access to a schema', 'public');
    }

    public function test_public_create_on_the_database_aborts_without_changing_public_privileges(): void
    {
        $this->database->statement('GRANT CREATE ON DATABASE '.$this->quote($this->databaseName).' TO PUBLIC');
        $this->assertProvisionRejected('PUBLIC CREATE access to the database', $this->databaseName);
    }

    public function test_public_sequence_usage_aborts_instead_of_allowing_counter_mutations(): void
    {
        $this->database->statement('CREATE SEQUENCE public.private_sequence');
        $this->database->statement('GRANT USAGE ON SEQUENCE public.private_sequence TO PUBLIC');
        $this->assertProvisionRejected('PUBLIC access to advance or modify a sequence', 'public.private_sequence');
    }

    public function test_allowed_partition_parent_and_child_remain_readable(): void
    {
        $this->database->statement('CREATE SCHEMA audit');
        $this->database->statement('CREATE TABLE public.allowed_events (id integer) PARTITION BY RANGE (id)');
        $this->database->statement('CREATE TABLE audit.allowed_event_partition PARTITION OF public.allowed_events FOR VALUES FROM (0) TO (10)');
        $this->database->statement('INSERT INTO public.allowed_events VALUES (1)');
        $this->provision();
        $reader = $this->reader();

        $this->assertCount(1, $reader->select('SELECT * FROM public.allowed_events'));
        $this->assertCount(1, $reader->select('SELECT * FROM audit.allowed_event_partition'));
    }

    public function test_existing_role_is_rejected_without_changing_its_attributes_or_grants(): void
    {
        $this->admin->statement('CREATE ROLE '.$this->quote($this->role).' NOLOGIN CREATEDB');
        $this->database->statement('GRANT SELECT ON public.users TO '.$this->quote($this->role));

        try {
            $this->provision();
            $this->fail('A pre-existing role was taken over.');
        } catch (RuntimeException) {
            $role = $this->admin->selectOne('SELECT rolcanlogin, rolcreatedb FROM pg_roles WHERE rolname = ?', [$this->role]);
            $this->assertFalse($role->rolcanlogin);
            $this->assertTrue($role->rolcreatedb);
            $this->assertTrue($this->database->selectOne("SELECT has_table_privilege(?, 'public.users', 'SELECT') AS readable", [$this->role])->readable);
        }
    }

    public function test_role_managed_by_another_database_is_rejected_without_modifying_it(): void
    {
        $otherDatabase = $this->admin->selectOne('SELECT oid::text AS oid FROM pg_database WHERE datname = current_database()');
        $marker = 'soar.analytics.reporting-role.2026-11-21:'.$otherDatabase->oid;
        $this->admin->statement('CREATE ROLE '.$this->quote($this->role).' NOLOGIN CREATEDB');
        $this->admin->statement('COMMENT ON ROLE '.$this->quote($this->role).' IS '.$this->admin->getPdo()->quote($marker));
        $this->database->statement('GRANT SELECT ON public.users TO '.$this->quote($this->role));

        try {
            $this->provision();
            $this->fail('A role managed by another database was taken over.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($this->role, $exception->getMessage());
            $role = $this->admin->selectOne("SELECT rolcanlogin, rolcreatedb, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
            $this->assertFalse($role->rolcanlogin);
            $this->assertTrue($role->rolcreatedb);
            $this->assertSame($marker, $role->marker);
            $this->assertTrue($this->database->selectOne("SELECT has_table_privilege(?, 'public.users', 'SELECT') AS readable", [$this->role])->readable);
        }
    }

    public function test_migrate_fresh_twice_recreates_only_its_managed_role_and_applies_current_configuration(): void
    {
        // Every destructive command is explicitly confined to this test's database.
        $this->assertMatchesRegularExpression('/^analytics_reporting_test_[a-f0-9]{16}$/D', $this->databaseName);
        $this->assertSame($this->databaseName, $this->database->getDatabaseName());
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'analytics-reporting-fresh-'.bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($directory));
        $fixturePath = $directory.DIRECTORY_SEPARATOR.'2026_11_20_000000_create_reporting_fresh_fixture.php';
        $reportingPath = $directory.DIRECTORY_SEPARATOR.'2026_11_21_120000_create_analytics_postgres_reporting_role.php';

        try {
            $fixture = <<<'PHP'
<?php

return new class extends \Illuminate\Database\Migrations\Migration
{
    public function up(): void
    {
        foreach (['users', 'activity_log', 'chat_history', 'orders'] as $table) {
            \Illuminate\Support\Facades\DB::statement('CREATE TABLE public.'.$table.' (id integer PRIMARY KEY, payload text)');
            \Illuminate\Support\Facades\DB::insert('INSERT INTO public.'.$table." VALUES (1, 'fresh fixture')");
        }
    }

    public function down(): void {}
};
PHP;
            $this->assertNotFalse(file_put_contents($fixturePath, $fixture));
            $this->assertTrue(copy(database_path('migrations/2026_11_21_120000_create_analytics_postgres_reporting_role.php'), $reportingPath));
            // Fresh only wipes an existing database when the repository exists.
            $this->database->statement('CREATE TABLE migrations (id serial PRIMARY KEY, migration varchar(255) NOT NULL, batch integer NOT NULL)');
            config([
                'analytics.reporting.role' => $this->role,
                'analytics.reporting.password' => self::READER_PASSWORD,
                'analytics.reporting.excluded_tables' => ['users', 'activity_log', 'chat_history'],
            ]);
            $options = [
                '--database' => $this->database->getName(),
                '--path' => [$directory],
                '--realpath' => true,
                '--force' => true,
            ];

            $this->assertSame(0, Artisan::call('migrate:fresh', $options), Artisan::output());
            $this->assertTrue($this->database->table('migrations')->where('migration', basename($reportingPath, '.php'))->exists());
            $before = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
            $this->assertNotNull($before);
            $databaseOid = $this->database->selectOne('SELECT oid::text AS oid FROM pg_database WHERE datname = current_database()')->oid;
            $this->assertSame('soar.analytics.reporting-role.2026-11-21:'.$databaseOid, $before->marker);
            $reader = $this->reader();
            $this->assertSame('fresh fixture', $reader->selectOne('SELECT payload FROM public.orders WHERE id = 1')->payload);
            $this->assertDenied($reader, 'SELECT * FROM public.users');
            DB::purge($reader->getName());

            $rotatedPassword = 'Fresh-rotated-reader-password-92';
            config([
                'analytics.reporting.password' => $rotatedPassword,
                'analytics.reporting.excluded_tables' => ['users', 'chat_history', 'orders'],
            ]);
            $this->assertSame(0, Artisan::call('migrate:fresh', $options), Artisan::output());
            $this->assertTrue($this->database->table('migrations')->where('migration', basename($reportingPath, '.php'))->exists());
            $after = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
            $this->assertNotNull($after);
            $this->assertNotSame($before->oid, $after->oid, 'Fresh should recreate only the role marked for this database.');
            $this->assertSame($before->marker, $after->marker);
            $reader = $this->connect('reporting_rotated_'.bin2hex(random_bytes(8)), [
                ...$this->database->getConfig(),
                'username' => $this->role,
                'password' => $rotatedPassword,
            ]);
            $this->assertSame($this->role, $reader->selectOne('SELECT current_user AS name')->name);
            $this->assertSame('fresh fixture', $reader->selectOne('SELECT payload FROM public.activity_log WHERE id = 1')->payload);
            foreach (['users', 'chat_history', 'orders'] as $table) {
                $this->assertDenied($reader, 'SELECT * FROM public.'.$this->quote($table));
            }
            $this->assertSame(1, (int) $this->database->selectOne('SELECT count(*) AS total FROM public.orders')->total);
        } finally {
            foreach ([$fixturePath, $reportingPath] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($directory);
        }
    }

    public function test_reprovisioning_its_managed_role_removes_old_grants_and_rotates_its_password(): void
    {
        $this->provision();
        $before = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
        $reader = $this->reader();
        $this->assertCount(1, $reader->select('SELECT * FROM public.orders'));
        $this->assertDenied($reader, 'SELECT * FROM public.activity_log');
        DB::purge($reader->getName());
        $password = 'Reprovisioned-reader-password-42';

        app(PostgresReportingAccess::class)->provision($this->database, $this->role, $password, ['users', 'orders']);

        $after = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
        $this->assertNotSame($before->oid, $after->oid);
        $this->assertSame($before->marker, $after->marker);
        $reader = $this->connect('reporting_reprovisioned_'.bin2hex(random_bytes(8)), [
            ...$this->database->getConfig(),
            'username' => $this->role,
            'password' => $password,
        ]);
        $this->assertSame($this->role, $reader->selectOne('SELECT current_user AS name')->name);
        $this->assertCount(1, $reader->select('SELECT * FROM public.activity_log'));
        $this->assertDenied($reader, 'SELECT * FROM public.users');
        $this->assertDenied($reader, 'SELECT * FROM public.orders');
        $this->assertDenied($reader, "INSERT INTO public.activity_log VALUES (2, 'write')");
    }

    public function test_unsafe_reprovisioning_rolls_back_role_password_and_existing_grants(): void
    {
        $this->provision();
        $before = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
        $this->database->statement('GRANT SELECT ON public.users TO PUBLIC');

        try {
            app(PostgresReportingAccess::class)->provision($this->database, $this->role, 'Failed-rotation-password-93', ['users', 'orders']);
            $this->fail('Unsafe PUBLIC access unexpectedly allowed reprovisioning.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('read access to an excluded table', $exception->getMessage());
        }

        $after = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
        $this->assertEquals($before, $after, 'The transaction must preserve the original role when reprovisioning fails.');
        $reader = $this->reader();
        $this->assertSame($this->role, $reader->selectOne('SELECT current_user AS name')->name);
        $this->assertCount(1, $reader->select('SELECT * FROM public.orders'));
        $this->assertDenied($reader, 'SELECT * FROM public.activity_log');
        $this->assertTrue($this->database->selectOne("SELECT has_table_privilege(?, 'public.orders', 'SELECT') AS readable", [$this->role])->readable);
        $publicPrivileges = $this->database->select("SELECT privilege_type FROM information_schema.table_privileges WHERE table_schema = 'public' AND table_name = 'users' AND grantee = 'PUBLIC'");
        $this->assertContains('SELECT', array_column($publicPrivileges, 'privilege_type'));
    }

    public function test_managed_role_memberships_prevent_reprovisioning_in_either_direction(): void
    {
        $this->provision();
        $before = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
        $administrator = $this->database->selectOne('SELECT current_user AS name')->name;

        foreach ([[$administrator, $this->role], [$this->role, $administrator]] as [$granted, $member]) {
            $grant = $this->quote($granted).' TO '.$this->quote($member);
            $revoke = $this->quote($granted).' FROM '.$this->quote($member);
            $this->database->statement('GRANT '.$grant);
            try {
                try {
                    app(PostgresReportingAccess::class)->provision($this->database, $this->role, 'Rejected-membership-password-21', ['users', 'orders']);
                    $this->fail('A managed role with memberships was recreated.');
                } catch (RuntimeException $exception) {
                    $this->assertStringContainsString('memberships', $exception->getMessage());
                }

                $after = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
                $this->assertEquals($before, $after);
                $this->assertNotNull($this->admin->selectOne(
                    'SELECT 1 FROM pg_auth_members WHERE roleid = (SELECT oid FROM pg_roles WHERE rolname = ?) AND member = (SELECT oid FROM pg_roles WHERE rolname = ?)',
                    [$granted, $member],
                ));
                $reader = $this->reader();
                $this->assertSame($this->role, $reader->selectOne('SELECT current_user AS name')->name);
                $this->assertCount(1, $reader->select('SELECT * FROM public.orders'));
                DB::purge($reader->getName());
            } finally {
                $this->database->statement('REVOKE '.$revoke);
            }
        }
    }

    public function test_reprovisioning_a_managed_role_with_owned_objects_preserves_its_role_password_and_data(): void
    {
        $this->provision();
        $this->database->statement('CREATE TABLE public.reader_owned (id integer PRIMARY KEY, payload text)');
        $this->database->insert("INSERT INTO public.reader_owned VALUES (1, 'owned fixture')");
        $this->database->statement('ALTER TABLE public.reader_owned OWNER TO '.$this->quote($this->role));
        $before = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);

        try {
            app(PostgresReportingAccess::class)->provision($this->database, $this->role, 'Rejected-owned-object-password-24', ['users', 'orders']);
            $this->fail('A managed role owning data was recreated.');
        } catch (QueryException $exception) {
            $this->assertSame('2BP01', (string) $exception->getCode());
        }

        $after = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
        $this->assertEquals($before, $after);
        $this->assertSame('owned fixture', $this->database->selectOne('SELECT payload FROM public.reader_owned WHERE id = 1')->payload);
        $reader = $this->reader();
        $this->assertSame($this->role, $reader->selectOne('SELECT current_user AS name')->name);
        $this->assertCount(1, $reader->select('SELECT * FROM public.orders'));
        $this->assertSame('owned fixture', $reader->selectOne('SELECT payload FROM public.reader_owned WHERE id = 1')->payload);
        $this->assertDenied($reader, 'SELECT * FROM public.activity_log');
    }

    public function test_reprovisioning_with_an_external_database_grant_preserves_existing_role_and_grants(): void
    {
        $this->provision();
        $externalDatabase = $this->admin->getDatabaseName();
        $this->assertNotSame($this->databaseName, $externalDatabase);
        $before = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
        $this->admin->statement('GRANT CONNECT ON DATABASE '.$this->quote($externalDatabase).' TO '.$this->quote($this->role));

        try {
            try {
                app(PostgresReportingAccess::class)->provision($this->database, $this->role, 'Rejected-external-grant-password-25', ['users', 'orders']);
                $this->fail('A role with privileges outside the fixture database was recreated.');
            } catch (QueryException $exception) {
                $this->assertSame('2BP01', (string) $exception->getCode());
            }

            $after = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
            $this->assertEquals($before, $after);
            $this->assertNotNull($this->admin->selectOne(
                "SELECT 1 FROM pg_database d CROSS JOIN LATERAL aclexplode(d.datacl) a
                 JOIN pg_roles r ON r.oid = a.grantee
                 WHERE d.datname = ? AND r.rolname = ? AND a.privilege_type = 'CONNECT'",
                [$externalDatabase, $this->role],
            ));
            $reader = $this->reader();
            $this->assertSame($this->role, $reader->selectOne('SELECT current_user AS name')->name);
            $this->assertCount(1, $reader->select('SELECT * FROM public.orders'));
            $this->assertDenied($reader, 'SELECT * FROM public.activity_log');
        } finally {
            // The only external ACL changed by this fixture belongs to its unique role.
            $this->admin->statement('REVOKE CONNECT ON DATABASE '.$this->quote($externalDatabase).' FROM '.$this->quote($this->role));
        }
    }

    public function test_reprovisioning_through_the_reporting_account_is_rejected_before_ddl(): void
    {
        $this->provision();
        $before = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
        $reader = $this->reader();
        $reader->enableQueryLog();

        try {
            app(PostgresReportingAccess::class)->provision($reader, $this->role, 'Rejected-self-migration-password-26', ['users', 'orders']);
            $this->fail('The reporting account attempted to recreate its own role.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('administrator account separate from the reporting role', $exception->getMessage());
        }

        foreach ($reader->getQueryLog() as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(CREATE|ALTER|DROP|GRANT|REVOKE)\b/i', $query['query']);
        }
        $reader->disableQueryLog();
        $after = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
        $this->assertEquals($before, $after);
        $this->assertSame($this->role, $reader->selectOne('SELECT current_user AS name')->name);
        $this->assertCount(1, $reader->select('SELECT * FROM public.orders'));
        $this->assertDenied($reader, 'SELECT * FROM public.users');
    }

    public function test_postgres_16_createrole_administrators_can_reprovision_with_their_safe_automatic_membership(): void
    {
        $version = (int) $this->admin->selectOne('SHOW server_version_num')->server_version_num;
        if ($version < 160000) {
            $this->markTestSkipped('The automatic CREATEROLE management membership was introduced in PostgreSQL 16.');
        }

        $suffix = bin2hex(random_bytes(8));
        $creatorName = 'analytics_test_creator_'.$suffix;
        $creatorConnectionName = 'reporting_creator_'.$suffix;
        $administrator = $this->admin->selectOne('SELECT current_user AS name')->name;
        $creatorPassword = 'Reporting-creator-test-only-password-64';
        $creatorCreated = false;

        try {
            $this->admin->statement('CREATE ROLE '.$this->quote($creatorName).' LOGIN CREATEROLE NOINHERIT PASSWORD '.$this->admin->getPdo()->quote($creatorPassword));
            $creatorCreated = true;
            $this->admin->statement('ALTER DATABASE '.$this->quote($this->databaseName).' OWNER TO '.$this->quote($creatorName));
            foreach (['users', 'activity_log', 'chat_history', 'orders'] as $table) {
                $this->database->statement('ALTER TABLE public.'.$this->quote($table).' OWNER TO '.$this->quote($creatorName));
            }
            $creator = $this->connect($creatorConnectionName, [
                ...$this->database->getConfig(),
                'username' => $creatorName,
                'password' => $creatorPassword,
            ]);
            $this->assertSame($creatorName, $creator->selectOne('SELECT current_user AS name')->name);
            $creator->statement("SET createrole_self_grant = ''");

            app(PostgresReportingAccess::class)->provision($creator, $this->role, self::READER_PASSWORD, ['users', 'activity_log', 'chat_history']);
            $before = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
            $membership = $this->admin->selectOne(
                "SELECT m.admin_option, (to_jsonb(m)->>'inherit_option')::boolean AS inherit_option,
                    (to_jsonb(m)->>'set_option')::boolean AS set_option
                 FROM pg_auth_members m JOIN pg_roles granted ON granted.oid = m.roleid
                 JOIN pg_roles member ON member.oid = m.member
                 WHERE granted.rolname = ? AND member.rolname = ?",
                [$this->role, $creatorName],
            );
            $this->assertNotNull($membership);
            $this->assertTrue($membership->admin_option);
            $this->assertFalse($membership->inherit_option);
            $this->assertFalse($membership->set_option);
            $reader = $this->reader();
            $this->assertCount(1, $reader->select('SELECT * FROM public.orders'));
            $this->assertDenied($reader, 'SELECT * FROM public.users');
            DB::purge($reader->getName());

            app(PostgresReportingAccess::class)->provision($creator, $this->role, self::READER_PASSWORD, ['users', 'activity_log', 'chat_history']);

            $after = $this->admin->selectOne("SELECT oid::text AS oid, shobj_description(oid, 'pg_authid') AS marker FROM pg_roles WHERE rolname = ?", [$this->role]);
            $this->assertNotSame($before->oid, $after->oid);
            $this->assertSame($before->marker, $after->marker);
            $afterMembership = $this->admin->selectOne(
                "SELECT m.admin_option, (to_jsonb(m)->>'inherit_option')::boolean AS inherit_option,
                    (to_jsonb(m)->>'set_option')::boolean AS set_option
                 FROM pg_auth_members m JOIN pg_roles granted ON granted.oid = m.roleid
                 JOIN pg_roles member ON member.oid = m.member
                 WHERE granted.rolname = ? AND member.rolname = ?",
                [$this->role, $creatorName],
            );
            $this->assertEquals($membership, $afterMembership);
            $reader = $this->reader();
            $this->assertSame($this->role, $reader->selectOne('SELECT current_user AS name')->name);
            $this->assertCount(1, $reader->select('SELECT * FROM public.orders'));
            $this->assertDenied($reader, 'SELECT * FROM public.users');
        } finally {
            DB::purge($creatorConnectionName);
            if ($creatorCreated) {
                if (! preg_match('/^analytics_test_creator_[a-f0-9]{16}$/D', $creatorName) ||
                    ! preg_match('/^analytics_reporting_test_[a-f0-9]{16}$/D', $this->databaseName)) {
                    throw new RuntimeException('Refusing to clean unexpected CREATEROLE integration fixtures.');
                }
                foreach (['users', 'activity_log', 'chat_history', 'orders'] as $table) {
                    $this->database->statement('ALTER TABLE public.'.$this->quote($table).' OWNER TO '.$this->quote($administrator));
                }
                $this->admin->statement('ALTER DATABASE '.$this->quote($this->databaseName).' OWNER TO '.$this->quote($administrator));
                if ($this->admin->selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$this->role])) {
                    $this->admin->statement('REVOKE '.$this->quote($this->role).' FROM '.$this->quote($creatorName));
                }
                $this->admin->statement('DROP ROLE '.$this->quote($creatorName));
            }
        }
    }

    public function test_missing_password_and_invalid_role_names_leave_no_role(): void
    {
        foreach ([
            [$this->role, ''],
            ['', self::READER_PASSWORD],
            [str_repeat('r', 64), self::READER_PASSWORD],
            ["invalid\0role", self::READER_PASSWORD],
        ] as [$role, $password]) {
            try {
                app(PostgresReportingAccess::class)->provision($this->database, $role, $password, ['users']);
                $this->fail('Invalid reporting credentials were accepted.');
            } catch (RuntimeException) {
                $this->assertRoleAbsent();
            }
        }
    }

    public function test_pretend_does_not_create_or_drop_roles_even_without_a_password(): void
    {
        $this->database->pretend(fn () => app(PostgresReportingAccess::class)->provision($this->database, $this->role, '', ['users']));
        $this->assertRoleAbsent();

        $this->provision();
        $this->database->pretend(fn () => app(PostgresReportingAccess::class)->rollback($this->database));
        $this->assertCount(1, $this->reader()->select('SELECT * FROM public.orders'));
    }

    public function test_actual_migration_uses_configured_role_password_and_exclusions(): void
    {
        $this->database->statement('CREATE TABLE public.migration_excluded (id integer)');
        config([
            'database.default' => $this->database->getName(),
            'analytics.reporting.role' => $this->role,
            'analytics.reporting.password' => self::READER_PASSWORD,
            'analytics.reporting.excluded_tables' => ['users', 'activity_log', 'chat_history', 'migration_excluded'],
        ]);
        $migration = require database_path('migrations/2026_11_21_120000_create_analytics_postgres_reporting_role.php');

        $migration->up();
        $reader = $this->reader();
        $this->assertCount(1, $reader->select('SELECT * FROM public.orders'));
        $this->assertDenied($reader, 'SELECT * FROM public.migration_excluded');
        $this->assertDenied($reader, 'SELECT * FROM public.users');

        config(['analytics.reporting.role' => 'renamed_after_migration']);
        $migration->down();
        $this->assertRoleAbsent();
        $this->assertCount(1, $this->database->select('SELECT * FROM public.orders'));
    }

    public function test_excluded_sequence_names_do_not_break_provisioning(): void
    {
        $this->database->statement('CREATE SEQUENCE public.private_sequence');
        $this->provision(['users', 'activity_log', 'chat_history', 'private_sequence']);
        $reader = $this->reader();

        $this->assertCount(1, $reader->select('SELECT * FROM public.orders'));
        $this->assertDenied($reader, "SELECT nextval('public.private_sequence')");
    }

    public function test_rollback_finds_the_managed_role_after_configuration_changes_and_preserves_data(): void
    {
        $this->provision();
        config(['analytics.reporting.role' => 'configuration_changed_after_migrate']);

        app(PostgresReportingAccess::class)->rollback($this->database);
        $this->assertRoleAbsent();
        app(PostgresReportingAccess::class)->rollback($this->database);
        $this->assertCount(1, $this->database->select('SELECT * FROM public.users'));
        $this->assertCount(1, $this->database->select('SELECT * FROM public.orders'));
    }

    public function test_rollback_with_owned_objects_fails_safely_without_deleting_objects_or_permissions(): void
    {
        $this->provision();
        $this->database->statement('CREATE TABLE public.reader_owned (id integer)');
        $this->database->statement('ALTER TABLE public.reader_owned OWNER TO '.$this->quote($this->role));

        try {
            app(PostgresReportingAccess::class)->rollback($this->database);
            $this->fail('Rollback unexpectedly removed a role owning objects.');
        } catch (RuntimeException) {
            $this->assertNotNull($this->admin->selectOne('SELECT rolname FROM pg_roles WHERE rolname = ?', [$this->role]));
            $this->assertSame([], $this->database->select('SELECT * FROM public.reader_owned'));
            $this->assertCount(1, $this->reader()->select('SELECT * FROM public.orders'));
        }
    }
}

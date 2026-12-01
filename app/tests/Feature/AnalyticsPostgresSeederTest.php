<?php

namespace Tests\Feature;

use App\Domain\Analytics\Drivers\ConnectionManager;
use App\Models\AnalyticsConnection;
use App\Models\AnalyticsDashboard;
use App\Models\AnalyticsDashboardWidget;
use App\Models\AnalyticsReport;
use App\Models\User;
use Database\Seeders\AnalyticsPostgresSeeder;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;
use Tests\TestCase;

class AnalyticsPostgresSeederTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private array $options = [];

    private array $profile = [
        'driver' => 'pgsql',
        'host' => 'db',
        'port' => 5432,
        'database' => 'soar_app',
        'username' => 'soar-reader',
        'password' => 'seed-only-secret',
        'charset' => 'utf8',
        'prefix' => '',
        'search_path' => 'public',
        'sslmode' => 'prefer',
    ];

    private array $catalog = [[
        'key' => 'public.incidents',
        'name' => 'incidents',
        'schema' => 'public',
        'kind' => 'table',
        'fields' => [
            ['key' => 'id', 'name' => 'id', 'type' => 'number', 'raw_type' => 'bigint', 'primary' => true],
            ['key' => 'severity', 'name' => 'severity', 'type' => 'text', 'raw_type' => 'text'],
        ],
    ]];

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(null);
        $this->owner = User::factory()->create();
        $this->setProfile($this->profile);
        config(['analytics.reporting.role' => 'soar_reporting_test', 'analytics.reporting.password' => 'reporting-only-secret']);
    }

    private function setProfile(array $profile): void
    {
        DB::purge('pgsql');
        config()->set('database.connections.pgsql', $profile);
    }

    private function manager(): MockInterface
    {
        return $this->mock(ConnectionManager::class);
    }

    private function runSeeder(): void
    {
        $seeder = $this->app->make(AnalyticsPostgresSeeder::class);
        $seeder->options = array_replace($seeder->options, $this->options);
        $seeder->run();
    }

    private function invalidSeeder(): ValidationException
    {
        try {
            $this->runSeeder();
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
            $this->assertStringNotContainsString('seed-only-secret', $exception->getMessage());
            $this->assertStringNotContainsString('url-only-secret', $exception->getMessage());
            $this->assertStringNotContainsString('reporting-only-secret', $exception->getMessage());
            $this->assertStringNotContainsString('admin-profile-secret', $exception->getMessage());

            return $exception;
        }

        $this->fail('The invalid PostgreSQL source or owner was accepted.');
    }

    private function assertOnlyConnectionArtifacts(int $count): void
    {
        $this->assertDatabaseCount('analytics_connections', $count);
        foreach (['analytics_folders', 'analytics_reports', 'analytics_dashboards', 'analytics_dashboard_widgets', 'analytics_dashboard_revisions'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_default_profile_creates_an_encrypted_source_and_syncs_before_the_write_transaction(): void
    {
        $transactionLevel = DB::connection()->transactionLevel();
        $this->manager()->shouldReceive('catalog')->once()->withArgs(function (AnalyticsConnection $connection) use ($transactionLevel) {
            $this->assertFalse($connection->exists);
            $this->assertSame($this->owner->id, $connection->owner_id);
            $this->assertSame('pgsql', $connection->driver);
            $this->assertSame('db', $connection->configuration['host']);
            $this->assertSame('soar_app', $connection->configuration['database']);
            $this->assertSame('soar_reporting_test', $connection->configuration['username']);
            $this->assertSame('reporting-only-secret', $connection->configuration['password']);
            $this->assertSame($transactionLevel, DB::connection()->transactionLevel());

            return true;
        })->andReturn($this->catalog);

        $this->runSeeder();

        $connection = AnalyticsConnection::sole();
        $this->assertSame('unisq', $connection->name);
        $this->assertSame('pgsql', $connection->driver);
        $this->assertSame('pgsql', $connection->metadata['_postgres_seed_profile']);
        $this->assertSame($this->catalog, $connection->catalog);
        $this->assertNotNull($connection->synced_at);
        $this->assertSame('prefer', $connection->configuration['sslmode']);
        $this->assertSame(5432, (int) $connection->configuration['port']);
        $this->assertSame('soar_reporting_test', $connection->configuration['username']);
        $this->assertSame('reporting-only-secret', $connection->configuration['password']);
        $this->assertStringNotContainsString('reporting-only-secret', $connection->getRawOriginal('configuration'));
        $this->assertStringNotContainsString('reporting-only-secret', json_encode($connection->publicData()));
        $this->assertSame($this->profile, config('database.connections.pgsql'));
        $this->assertStringNotContainsString('seed-only-secret', $connection->getRawOriginal('configuration'));
        $this->assertStringNotContainsString('seed-only-secret', json_encode($connection->publicData()));
        $this->assertInstanceOf(\Closure::class, DB::connection('pgsql')->getRawPdo(), 'Reading Laravel configuration must not open a PostgreSQL PDO.');
        $this->assertSame('sqlite', DB::getDefaultConnection());
        $this->assertDatabaseCount('users', 1);
        $this->assertOnlyConnectionArtifacts(1);
    }

    public function test_laravel_database_url_is_normalized_before_mapping_source_fields(): void
    {
        $this->setProfile(array_replace($this->profile, [
            'url' => 'postgresql://url-reader:url-only-secret@source_db:5544/soar_app?sslmode=require',
            'host' => 'obsolete.test', 'database' => 'obsolete', 'username' => 'obsolete',
        ]));
        $this->options['sync'] = false;
        $this->manager()->shouldNotReceive('catalog');

        $this->runSeeder();

        $configuration = AnalyticsConnection::sole()->configuration;
        $this->assertSame('source_db', $configuration['host']);
        $this->assertSame('soar_app', $configuration['database']);
        $this->assertSame('soar_reporting_test', $configuration['username']);
        $this->assertSame('reporting-only-secret', $configuration['password']);
        $this->assertSame('url-reader', DB::connection('pgsql')->getConfig('username'));
        $this->assertSame('url-only-secret', DB::connection('pgsql')->getConfig('password'));
        $this->assertSame(5544, (int) $configuration['port']);
        $this->assertSame('require', $configuration['sslmode']);
        $this->assertArrayNotHasKey('url', $configuration);
        $this->assertNull(AnalyticsConnection::sole()->catalog);
        $this->assertNull(AnalyticsConnection::sole()->synced_at);
        $this->assertInstanceOf(\Closure::class, DB::connection('pgsql')->getRawPdo());
        $this->assertOnlyConnectionArtifacts(1);
    }

    public function test_rerun_preserves_edited_credentials_endpoint_name_and_metadata(): void
    {
        $syncCount = 0;
        $this->manager()->shouldReceive('catalog')->twice()->withArgs(function (AnalyticsConnection $connection) use (&$syncCount) {
            if (++$syncCount === 2) {
                $this->assertSame('edited-db', $connection->configuration['host']);
                $this->assertSame('edited-reader', $connection->configuration['username']);
                $this->assertSame('user-edited-secret', $connection->configuration['password']);
            }

            return true;
        })->andReturn($this->catalog, [...$this->catalog, [
            'key' => 'public.audit_log', 'name' => 'audit_log', 'schema' => 'public', 'kind' => 'view', 'fields' => [],
        ]]);
        $this->runSeeder();
        $connection = AnalyticsConnection::sole();
        $id = $connection->id;
        $customConfiguration = array_replace($connection->configuration, [
            'host' => 'edited-db', 'username' => 'edited-reader', 'password' => 'user-edited-secret',
        ]);
        $connection->update([
            'name' => 'My renamed production source',
            'configuration' => $customConfiguration,
            'metadata' => [...$connection->metadata, 'custom' => ['keep' => true]],
        ]);
        $encryptedConfiguration = $connection->refresh()->getRawOriginal('configuration');
        $this->setProfile(array_replace($this->profile, ['host' => 'https://changed-profile.invalid', 'port' => 70000, 'password' => 'rotated-profile-secret']));
        config(['analytics.reporting.role' => 'rotated_reporting_role', 'analytics.reporting.password' => 'rotated-reporting-secret']);
        $firstSync = $connection->synced_at;
        $this->travel(1)->minute();

        $this->runSeeder();

        $connection = AnalyticsConnection::sole();
        $this->assertSame($id, $connection->id);
        $this->assertSame('My renamed production source', $connection->name);
        $this->assertSame($customConfiguration, $connection->configuration);
        $this->assertSame($encryptedConfiguration, $connection->getRawOriginal('configuration'));
        $this->assertSame(['keep' => true], $connection->metadata['custom']);
        $this->assertCount(2, $connection->catalog);
        $this->assertTrue($connection->synced_at->greaterThan($firstSync));
        $this->assertOnlyConnectionArtifacts(1);
    }

    public function test_matching_existing_source_is_reused_without_replacing_its_configuration_when_sync_is_false(): void
    {
        $existingConfiguration = array_diff_key($this->profile, array_flip(['driver', 'prefix', 'charset', 'search_path']));
        $existingConfiguration['password'] = 'existing-form-password';
        $connection = AnalyticsConnection::create([
            'owner_id' => $this->owner->id, 'name' => 'Existing form source', 'driver' => 'pgsql',
            'configuration' => $existingConfiguration, 'metadata' => ['custom' => 'preserved'],
            'catalog' => [['key' => 'public.users', 'fields' => []]],
            'synced_at' => '2026-10-01 09:00:00',
        ]);
        $before = $connection->refresh()->getRawOriginal();
        $this->options['sync'] = false;
        $manager = $this->manager();
        $manager->shouldNotReceive('catalog');
        $manager->shouldNotReceive('driver');

        $this->runSeeder();

        $connection->refresh();
        $this->assertSame($connection->id, AnalyticsConnection::sole()->id);
        $this->assertSame('Existing form source', $connection->name);
        $this->assertSame($existingConfiguration, $connection->configuration);
        $this->assertSame($before['configuration'], $connection->getRawOriginal('configuration'));
        $this->assertSame('preserved', $connection->metadata['custom']);
        $this->assertSame('pgsql', $connection->metadata['_postgres_seed_profile']);
        $this->assertSame($before['catalog'], $connection->getRawOriginal('catalog'));
        $this->assertSame($before['synced_at'], $connection->getRawOriginal('synced_at'));
        $this->assertOnlyConnectionArtifacts(1);
    }

    public function test_sync_false_preserves_existing_catalog_and_last_sync_without_network_io(): void
    {
        $this->manager()->shouldReceive('catalog')->once()->andReturn($this->catalog);
        $this->runSeeder();
        $connection = AnalyticsConnection::sole();
        $firstSync = $connection->synced_at;
        $this->options['sync'] = false;
        $this->travel(1)->minute();

        $this->runSeeder();

        $this->assertSame($this->catalog, $connection->refresh()->catalog);
        $this->assertTrue($connection->synced_at->equalTo($firstSync));
        $this->assertOnlyConnectionArtifacts(1);
    }

    public function test_failed_first_sync_does_not_leave_a_partial_source_or_dashboard(): void
    {
        $this->manager()->shouldReceive('catalog')->once()->andThrow(ValidationException::withMessages([
            'connection' => 'The source schema could not be read.',
        ]));

        $exception = $this->invalidSeeder();

        $this->assertArrayHasKey('connection', $exception->errors());
        $this->assertOnlyConnectionArtifacts(0);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_cli_with_multiple_users_requires_an_existing_owner_email(): void
    {
        $other = User::factory()->create();
        $this->options['sync'] = false;
        $this->manager()->shouldNotReceive('catalog');

        $exception = $this->invalidSeeder();

        $this->assertArrayHasKey('owner_email', $exception->errors());
        $this->assertDatabaseCount('analytics_connections', 0);
        $this->options['owner_email'] = ' '.$other->email.' ';
        $this->runSeeder();
        $this->assertSame($other->id, AnalyticsConnection::sole()->owner_id);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_current_filament_guard_has_priority_over_default_laravel_guard(): void
    {
        $other = User::factory()->create();
        config()->set('auth.guards.analytics_filament', ['driver' => 'session', 'provider' => 'users']);
        Filament::setCurrentPanel(Panel::make()->id('postgres-seeder-test')->authGuard('analytics_filament'));
        $this->actingAs($other, 'web');
        Auth::guard('analytics_filament')->setUser($this->owner);
        $this->options['sync'] = false;
        $this->manager()->shouldNotReceive('catalog');

        $this->runSeeder();

        $this->assertSame($this->owner->id, AnalyticsConnection::sole()->owner_id);
        $this->assertSame($other->id, Auth::user()->id);
    }

    public function test_authenticated_owner_cannot_be_reassigned_to_another_email(): void
    {
        $other = User::factory()->create();
        $this->actingAs($this->owner);
        $this->options = ['owner_email' => $other->email, 'sync' => false];
        $this->manager()->shouldNotReceive('catalog');

        $exception = $this->invalidSeeder();

        $this->assertArrayHasKey('owner_email', $exception->errors());
        $this->assertOnlyConnectionArtifacts(0);
    }

    public function test_guest_web_request_cannot_claim_the_only_existing_user(): void
    {
        (new \ReflectionProperty($this->app, 'isRunningInConsole'))->setValue($this->app, false);
        $this->options = ['owner_email' => $this->owner->email, 'sync' => false];
        $this->manager()->shouldNotReceive('catalog');

        $exception = $this->invalidSeeder();

        $this->assertArrayHasKey('owner_email', $exception->errors());
        $this->assertOnlyConnectionArtifacts(0);
    }

    public function test_missing_or_non_postgresql_laravel_profile_is_rejected_without_source_io(): void
    {
        $this->setProfile(array_replace($this->profile, ['driver' => 'clickhouse']));
        $this->manager()->shouldNotReceive('catalog');

        $exception = $this->invalidSeeder();

        $this->assertArrayHasKey('laravel_connection', $exception->errors());
        $this->assertOnlyConnectionArtifacts(0);
    }

    public function test_fresh_source_never_stores_the_application_admin_credentials_or_changes_the_profile(): void
    {
        $this->setProfile(array_replace($this->profile, [
            'username' => 'application_admin',
            'password' => 'admin-profile-secret',
        ]));
        $profileBefore = config('database.connections.pgsql');
        $this->options['sync'] = false;
        $this->manager()->shouldNotReceive('catalog');

        $this->runSeeder();

        $source = AnalyticsConnection::sole();
        $this->assertSame('soar_reporting_test', $source->configuration['username']);
        $this->assertSame('reporting-only-secret', $source->configuration['password']);
        $this->assertStringNotContainsString('application_admin', json_encode($source->configuration));
        $this->assertStringNotContainsString('admin-profile-secret', json_encode($source->configuration));
        $this->assertSame($profileBefore, config('database.connections.pgsql'));
        $this->assertSame('application_admin', DB::connection('pgsql')->getConfig('username'));
        $this->assertSame('admin-profile-secret', DB::connection('pgsql')->getConfig('password'));
        $this->assertInstanceOf(\Closure::class, DB::connection('pgsql')->getRawPdo());
        $this->assertOnlyConnectionArtifacts(1);
    }

    public function test_missing_or_invalid_reporting_credentials_never_fall_back_to_the_application_account(): void
    {
        $this->options['sync'] = false;
        $this->manager()->shouldNotReceive('catalog');
        $profileBefore = config('database.connections.pgsql');

        foreach ([
            [null, 'reporting-only-secret', 'reporting_role'],
            ['', 'reporting-only-secret', 'reporting_role'],
            [str_repeat('r', 64), 'reporting-only-secret', 'reporting_role'],
            ["invalid\0role", 'reporting-only-secret', 'reporting_role'],
            ['soar_reporting_test', null, 'reporting_password'],
            ['soar_reporting_test', '', 'reporting_password'],
            ['soar_reporting_test', "invalid\0password", 'reporting_password'],
        ] as [$role, $password, $errorKey]) {
            config(['analytics.reporting.role' => $role, 'analytics.reporting.password' => $password]);

            $exception = $this->invalidSeeder();

            $this->assertArrayHasKey($errorKey, $exception->errors());
            $this->assertOnlyConnectionArtifacts(0);
            $this->assertSame($profileBefore, config('database.connections.pgsql'));
            $this->assertInstanceOf(\Closure::class, DB::connection('pgsql')->getRawPdo());
        }
    }

    public function test_invalid_endpoint_still_rejects_a_new_source_without_network_or_database_artifacts(): void
    {
        $this->manager()->shouldNotReceive('catalog');

        foreach (['https://invalid-host', ['db-primary', 'db-replica']] as $host) {
            $this->setProfile(array_replace($this->profile, ['host' => $host]));

            $exception = $this->invalidSeeder();

            $this->assertArrayHasKey('host', $exception->errors());
            $this->assertOnlyConnectionArtifacts(0);
        }
    }

    public function test_marked_existing_source_with_current_credentials_ignores_host_lists_in_a_changed_profile(): void
    {
        $connection = AnalyticsConnection::create([
            'owner_id' => $this->owner->id,
            'name' => 'Existing marked source',
            'driver' => 'pgsql',
            'configuration' => [
                'host' => 'saved-working-db',
                'port' => 5432,
                'database' => 'saved_database',
                'username' => 'soar_reporting_test',
                'password' => 'reporting-only-secret',
                'sslmode' => 'prefer',
            ],
            'metadata' => ['_postgres_seed_profile' => 'pgsql', 'custom' => ['keep' => true]],
            'catalog' => $this->catalog,
            'synced_at' => '2026-10-01 09:00:00',
        ]);
        $before = $connection->refresh()->getRawOriginal();
        $this->setProfile(array_replace($this->profile, ['host' => ['db-primary', 'db-replica']]));
        $this->options['sync'] = false;
        $this->manager()->shouldNotReceive('catalog');

        $this->runSeeder();

        $this->assertSame($before, AnalyticsConnection::sole()->getRawOriginal());
        $this->assertSame(['db-primary', 'db-replica'], config('database.connections.pgsql.host'));
        $this->assertInstanceOf(\Closure::class, DB::connection('pgsql')->getRawPdo());
        $this->assertOnlyConnectionArtifacts(1);
    }

    public function test_rerun_preserves_deployed_report_queries_versions_timestamps_and_connection_identifiers(): void
    {
        $this->options['sync'] = false;
        $manager = $this->manager();
        $this->runSeeder();
        $connection = AnalyticsConnection::sole();
        $connection->update([
            'name' => 'Existing deployed report source',
            'configuration' => array_replace($connection->configuration, [
                'host' => 'deployed-db',
                'username' => 'deployed_report_reader',
                'password' => 'deployed-reader-secret',
            ]),
            'catalog' => [...$this->catalog, ['key' => 'public.users', 'fields' => []]],
            'synced_at' => '2026-10-01 09:00:00',
            'metadata' => [...$connection->metadata, 'custom' => ['preserve' => true]],
        ]);
        $query = [
            'connection_id' => $connection->id,
            'source' => 'public.incidents',
            'mode' => 'aggregate',
            'metrics' => [['key' => 'incidents', 'function' => 'count', 'field' => null]],
            'dimensions' => [['field' => 'severity', 'grain' => null]],
            'filters' => [['field' => 'severity', 'operator' => 'neq', 'value' => 'resolved']],
            'sort' => [['key' => 'incidents', 'direction' => 'desc']],
            'joins' => [],
            'expressions' => [],
            'limit' => 100,
        ];
        $report = AnalyticsReport::create([
            'owner_id' => $this->owner->id,
            'name' => 'Deployed incidents by severity',
            'description' => 'Existing deployed report must survive source seeding.',
            'query_definition' => $query,
            'display' => 'bar',
            'visualization_settings' => ['legend' => false, 'decimals' => 0],
            'version' => 7,
            'created_at' => '2026-10-01 09:00:00',
            'updated_at' => '2026-10-02 10:00:00',
        ]);
        $dashboard = AnalyticsDashboard::create([
            'owner_id' => $this->owner->id,
            'name' => 'Existing deployed dashboard',
            'description' => 'Keep original layout and references.',
            'settings' => ['refresh_seconds' => 60],
            'version' => 8,
            'created_at' => '2026-10-01 09:00:00',
            'updated_at' => '2026-10-02 10:00:00',
        ]);
        DB::table('analytics_dashboard_tabs')->insert([
            'dashboard_id' => $dashboard->id,
            'key' => 'main',
            'name' => 'Existing main tab',
            'position' => 0,
        ]);
        $widget = AnalyticsDashboardWidget::create([
            'dashboard_id' => $dashboard->id,
            'report_id' => $report->id,
            'key' => 'deployed_chart',
            'tab_key' => 'main',
            'type' => 'report',
            'x' => 0,
            'y' => 0,
            'w' => 12,
            'h' => 8,
            'settings' => ['title' => 'Existing report card'],
            'click_behavior' => ['type' => 'drill'],
        ]);
        $dashboardBefore = $dashboard->refresh()->getRawOriginal();
        $widgetBefore = $widget->refresh()->getRawOriginal();
        $tabsBefore = DB::table('analytics_dashboard_tabs')->get()->map(fn ($row) => (array) $row)->all();
        $sourceBefore = $connection->refresh()->getRawOriginal();
        $reportBefore = $report->refresh()->getRawOriginal();
        $this->setProfile(array_replace($this->profile, [
            'host' => 'https://changed-profile.invalid',
            'port' => 70000,
            'username' => 'changed_application_admin',
            'password' => 'changed-admin-secret',
        ]));
        $manager->shouldNotReceive('catalog');
        $manager->shouldNotReceive('driver');
        config(['analytics.reporting.role' => null, 'analytics.reporting.password' => null]);
        $this->travel(1)->day();

        $this->runSeeder();

        $this->assertDatabaseCount('analytics_connections', 1);
        $this->assertDatabaseCount('analytics_reports', 1);
        $this->assertSame($sourceBefore, AnalyticsConnection::sole()->getRawOriginal());
        $this->assertSame($reportBefore, AnalyticsReport::sole()->getRawOriginal());
        $this->assertSame($dashboardBefore, AnalyticsDashboard::sole()->getRawOriginal());
        $this->assertSame($widgetBefore, AnalyticsDashboardWidget::sole()->getRawOriginal());
        $this->assertSame($tabsBefore, DB::table('analytics_dashboard_tabs')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertSame($report->id, AnalyticsDashboardWidget::sole()->report_id);
        $this->assertSame($dashboard->id, AnalyticsDashboardWidget::sole()->dashboard_id);
        $this->assertSame($query, AnalyticsReport::sole()->query_definition);
        $this->assertSame($connection->id, AnalyticsReport::sole()->query_definition['connection_id']);
        $this->assertDatabaseCount('analytics_dashboards', 1);
        $this->assertDatabaseCount('analytics_dashboard_widgets', 1);
        $this->assertDatabaseCount('analytics_dashboard_tabs', 1);
        foreach (['analytics_folders', 'analytics_dashboard_revisions'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_failed_existing_sync_preserves_saved_credentials_catalog_metadata_and_sync_timestamp(): void
    {
        $configuration = array_replace($this->profile, [
            'host' => 'existing-working-db',
            'username' => 'existing_report_reader',
            'password' => 'existing-reader-secret',
        ]);
        $connection = AnalyticsConnection::create([
            'owner_id' => $this->owner->id,
            'name' => 'Existing working source',
            'driver' => 'pgsql',
            'configuration' => $configuration,
            'catalog' => $this->catalog,
            'metadata' => ['_postgres_seed_profile' => 'pgsql', 'custom' => ['keep' => true]],
            'synced_at' => '2026-10-01 09:00:00',
        ]);
        $before = $connection->refresh()->getRawOriginal();
        $this->setProfile(array_replace($this->profile, ['host' => 'https://invalid-profile-host']));
        $this->options['sync'] = true;
        $this->manager()->shouldReceive('catalog')->once()->withArgs(function (AnalyticsConnection $source) use ($connection, $configuration, $before) {
            $this->assertTrue($source->exists);
            $this->assertSame($connection->id, $source->id);
            $this->assertSame($configuration, $source->configuration);
            $this->assertSame($before, $connection->fresh()->getRawOriginal());

            return true;
        })->andThrow(ValidationException::withMessages(['connection' => 'Existing source is temporarily unreachable.']));
        $this->travel(1)->minute();

        $exception = $this->invalidSeeder();

        $this->assertArrayHasKey('connection', $exception->errors());
        $this->assertSame($before, AnalyticsConnection::sole()->getRawOriginal());
        $this->assertOnlyConnectionArtifacts(1);
    }

    public function test_existing_source_with_missing_reporting_credentials_is_untouched_without_network_io(): void
    {
        $connection = AnalyticsConnection::create([
            'owner_id' => $this->owner->id,
            'name' => 'Existing administrative source',
            'driver' => 'pgsql',
            'configuration' => $this->profile,
            'metadata' => ['_postgres_seed_profile' => 'pgsql', 'custom' => ['keep' => true]],
            'catalog' => $this->catalog,
            'synced_at' => '2026-10-01 09:00:00',
        ]);
        $before = $connection->refresh()->getRawOriginal();
        config(['analytics.reporting.role' => null, 'analytics.reporting.password' => null]);
        $this->options['sync'] = false;
        $manager = $this->manager();
        $manager->shouldNotReceive('catalog');
        $manager->shouldNotReceive('driver');

        $this->runSeeder();

        $this->assertSame($before, AnalyticsConnection::sole()->getRawOriginal());
        $this->assertOnlyConnectionArtifacts(1);
    }

    public function test_sources_owned_by_other_users_are_never_reused(): void
    {
        $other = User::factory()->create();
        $this->actingAs($this->owner);
        $otherConnection = AnalyticsConnection::create([
            'owner_id' => $other->id, 'name' => 'Other user source', 'driver' => 'pgsql',
            'configuration' => $this->profile, 'metadata' => ['_postgres_seed_profile' => 'pgsql'],
        ]);
        $this->options['sync'] = false;
        $this->manager()->shouldNotReceive('catalog');

        $this->runSeeder();

        $this->assertDatabaseCount('analytics_connections', 2);
        $this->assertSame($other->id, $otherConnection->refresh()->owner_id);
        $ownConnection = AnalyticsConnection::where('owner_id', $this->owner->id)->sole();
        $this->assertNotSame($otherConnection->id, $ownConnection->id);
        $this->assertSame('pgsql', $ownConnection->metadata['_postgres_seed_profile']);
    }
}

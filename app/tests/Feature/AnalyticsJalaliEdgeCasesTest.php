<?php

namespace Tests\Feature;

use App\Domain\Analytics\DrillResultPage;
use App\Domain\Analytics\DrillService;
use App\Domain\Analytics\Drivers\ConnectionManager;
use App\Domain\Analytics\Drivers\DatabaseDriver;
use App\Models\AnalyticsConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDO;
use Tests\TestCase;

class AnalyticsJalaliEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private AnalyticsConnection $connection;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Tehran']);
        $this->owner = User::factory()->create();
        $this->actingAs($this->owner);
        $this->path = storage_path('framework/jalali-edges-'.bin2hex(random_bytes(6)).'.sqlite');
        $fixture = new PDO('sqlite:'.$this->path);
        $fixture->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, date_only DATE, happened_at TIMESTAMP)');
        $insert = $fixture->prepare('INSERT INTO orders VALUES (?, ?, ?)');
        foreach ([
            [1, '2025-03-21', '2025-03-20T21:00:00Z'],
            [2, '2025-03-20', '2025-03-21 00:30:00'],
            [3, '2025-03-21', '2025-03-20T20:00:00Z'],
            [4, '2025-03-21', '2025-03-21T00:30:00+03:30'],
            [5, '2025-03-22', '2025-03-22T00:00:00Z'],
        ] as $row) {
            $insert->execute($row);
        }
        $insert = $fixture = null;
        $this->connection = AnalyticsConnection::create(['owner_id' => $this->owner->id, 'name' => 'Jalali edge fixture', 'driver' => 'sqlite', 'configuration' => ['path' => $this->path]]);
        app(ConnectionManager::class)->sync($this->connection);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (isset($this->path) && is_file($this->path)) {
            unlink($this->path);
        }
    }

    private function query(array $changes = []): array
    {
        return array_replace(['connection_id' => $this->connection->id, 'source' => 'orders', 'mode' => 'rows', 'metrics' => [], 'dimensions' => [], 'filters' => [], 'sort' => [['key' => 'id', 'direction' => 'asc']], 'joins' => [], 'expressions' => [], 'columns' => ['id', 'happened_at'], 'limit' => null, 'limit_explicit' => false], $changes);
    }

    public function test_repeated_native_calendar_filters_reuse_one_lookup_across_other_drill_operations(): void
    {
        $query = $this->query(['mode' => 'native', 'sql' => 'SELECT id, date_only FROM orders ORDER BY id', 'parameters' => []]);
        $service = app(DrillService::class);
        for ($index = 0; $index < 4; $index++) {
            $part = $index % 2 === 0 ? 'month' : 'quarter';
            $response = $service->apply($query, $this->owner->id, ['column_key' => 'date_only', 'row_index' => null, 'kind' => 'header'], 'filter:custom', [], ['operator' => 'in', 'date_part' => $part, 'value' => [1]]);
            $query = $response['query_definition'];
            $this->assertSame([1.0, 3.0, 4.0, 5.0], array_column($response['result']['rows'], 'id'));
            $this->assertSame(1, substr_count($query['sql'], 'WITH "analytics_jalali_calendar" AS'));
            $this->assertLessThan(20000, strlen($query['sql']));
            if ($index === 1) {
                $response = $service->apply($query, $this->owner->id, ['column_key' => 'date_only', 'row_index' => null, 'kind' => 'header'], 'sort:asc');
                $query = $response['query_definition'];
                $this->assertSame(1, substr_count($query['sql'], 'WITH "analytics_jalali_calendar" AS'));
            }
        }
        $this->assertCount(4, $query['parameters']);
        $this->assertSame(['id', 'date_only'], array_column($response['result']['columns'], 'key'));
    }

    public function test_paged_timestamp_search_matches_local_display_for_offset_and_naive_values(): void
    {
        $service = app(DrillResultPage::class);
        foreach (['1404/01/01', '۱۴۰۴/۰۱/۰۱ ۰۰:۳۰'] as $search) {
            $result = $service->run($this->query(), $this->owner->id, ['search' => $search]);
            $this->assertSame([1.0, 2.0, 4.0], array_column($result['rows'], 'id'));
            $this->assertSame($search, $result['meta']['pagination']['search']);
            $column = collect($result['columns'])->firstWhere('key', 'happened_at');
            foreach ($result['rows'] as $row) {
                $this->assertSame('1404/01/01 00:30', $column['display_values'][$row['happened_at']]);
            }
        }
        $previous = $service->run($this->query(), $this->owner->id, ['search' => '1403/12/30 23:30']);
        $this->assertSame([3.0], array_column($previous['rows'], 'id'));
        config(['app.timezone' => 'UTC']);
        $utc = $service->run($this->query(), $this->owner->id, ['search' => '1404/01/01']);
        $this->assertSame([2.0], array_column($utc['rows'], 'id'));
    }

    public function test_paged_date_only_search_keeps_local_midnight_instead_of_treating_it_as_an_instant(): void
    {
        $query = $this->query(['columns' => ['id', 'date_only']]);
        $service = app(DrillResultPage::class);
        foreach (['1404/01/01', '1404/01/01 00:00'] as $search) {
            $result = $service->run($query, $this->owner->id, ['search' => $search]);
            $this->assertSame([1.0, 3.0, 4.0], array_column($result['rows'], 'id'));
        }
        $result = $service->run($query, $this->owner->id, ['search' => '1404/01/01 00:30']);
        $this->assertSame([], $result['rows']);
    }

    public function test_postgres_search_binds_offsets_only_for_timezone_bearing_timestamps(): void
    {
        $driver = new class implements DatabaseDriver
        {
            public array $queries = [];

            public function catalog(): array
            {
                return [];
            }

            public function select(string $sql, array $bindings = []): array
            {
                $this->queries[] = ['sql' => $sql, 'bindings' => $bindings];

                return str_contains($sql, 'COUNT(*) AS') ? [['drill_total' => 0]] : [];
            }
        };
        $manager = \Mockery::mock(ConnectionManager::class);
        $manager->shouldReceive('driver')->andReturn($driver);
        $this->app->instance(ConnectionManager::class, $manager);
        foreach (['timestamp with time zone' => '2025-03-21 00:00:00+03:30', 'timestamp without time zone' => '2025-03-21', 'date' => '2025-03-21'] as $rawType => $expected) {
            $this->connection->update(['driver' => 'pgsql', 'configuration' => ['database' => 'fixture'], 'catalog' => [['key' => 'orders', 'label' => 'orders', 'fields' => [['key' => 'id', 'label' => 'id', 'type' => 'number', 'raw_type' => 'integer'], ['key' => 'happened_at', 'label' => 'happened_at', 'type' => 'date', 'raw_type' => $rawType]]]]]);
            app(DrillResultPage::class)->run($this->query(), $this->owner->id, ['search' => '1404/01/01']);
            $bindings = $driver->queries[array_key_last($driver->queries)]['bindings'];
            $this->assertSame($expected, $bindings['drill_page_date_1_from']);
        }
    }
}

<?php

namespace Tests\Feature;

use App\Domain\Analytics\DrillResultPage;
use App\Domain\Analytics\DrillService;
use App\Domain\Analytics\Drivers\ConnectionManager;
use App\Domain\Analytics\ReportRunner;
use App\Models\AnalyticsConnection;
use App\Models\AnalyticsDashboard;
use App\Models\AnalyticsReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PDO;
use Tests\TestCase;

class AnalyticsResultDateDisplayTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private AnalyticsConnection $connection;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'UTC', 'analytics.cache_seconds' => 60]);
        Cache::flush();
        $this->owner = User::factory()->create();
        $this->actingAs($this->owner);
        $this->path = storage_path('framework/result-dates-'.bin2hex(random_bytes(6)).'.sqlite');
        $pdo = new PDO('sqlite:'.$this->path);
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, ordered_at DATE, shipped_at TIMESTAMP, iso_text TEXT, amount DECIMAL)');
        $insert = $pdo->prepare('INSERT INTO orders VALUES (?, ?, ?, ?, ?)');
        foreach ([
            [1, null, null, '2026-11-29', 10],
            [2, '2026-11-29', '2026-11-29 13:45:27', '2026-11-29', 20],
            [3, '2025-03-20', '2025-03-20T21:00:00Z', '2025-03-20', 30],
            [4, '2025-03-21', '2025-03-21 00:00:00', '2025-03-21', 40],
            [5, 'not a date', '2026-02-30 08:00:00', '2026-11-29', 50],
            [6, '', '2026-11-29 09:30:00.123456+03:30', '2026-11-29', 60],
            [7, '2026-11-30', '2026-11-30 00:00:00.123456789', '2026-11-30', 70],
        ] as $row) {
            $insert->execute($row);
        }
        $insert = $pdo = null;
        $this->connection = AnalyticsConnection::create(['owner_id' => $this->owner->id, 'name' => 'Query date display', 'driver' => 'sqlite', 'configuration' => ['path' => $this->path]]);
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
        return array_replace(['connection_id' => $this->connection->id, 'source' => 'orders', 'mode' => 'rows', 'metrics' => [], 'dimensions' => [], 'filters' => [], 'sort' => [['key' => 'id', 'direction' => 'asc']], 'joins' => [], 'expressions' => [], 'columns' => ['id', 'ordered_at', 'shipped_at', 'iso_text', 'amount'], 'limit' => null, 'limit_explicit' => false], $changes);
    }

    private function column(array $result, string $key): array
    {
        $column = collect($result['columns'])->firstWhere('key', $key);
        $this->assertNotNull($column, 'Result column '.$key.' is missing.');

        return $column;
    }

    private function assertSignature(array $result): void
    {
        $this->assertSame(hash('sha256', json_encode([$result['columns'], $result['rows']])), $result['meta']['result_signature']);
    }

    public function test_structured_dates_and_timestamps_have_jalali_display_values_without_changing_raw_rows(): void
    {
        $result = app(ReportRunner::class)->run($this->query(), $this->owner->id);
        $date = $this->column($result, 'ordered_at');
        $timestamp = $this->column($result, 'shipped_at');
        $this->assertSame('date', $date['type']);
        $this->assertSame('1405/09/08 00:00', $date['display_values']['2026-11-29']);
        $this->assertSame('1403/12/30 00:00', $date['display_values']['2025-03-20']);
        $this->assertSame('1404/01/01 00:00', $date['display_values']['2025-03-21']);
        $this->assertSame('1405/09/08 13:45', $timestamp['display_values']['2026-11-29 13:45:27']);
        $this->assertSame('1405/09/08 06:00', $timestamp['display_values']['2026-11-29 09:30:00.123456+03:30']);
        $this->assertSame('1405/09/09 00:00', $timestamp['display_values']['2026-11-30 00:00:00.123456789']);
        $this->assertSame('2026-11-29', $result['rows'][1]['ordered_at']);
        $this->assertSame('2026-11-29 13:45:27', $result['rows'][1]['shipped_at']);
        $this->assertSame('2026-11-29', $result['rows'][1]['iso_text']);
        $text = $this->column($result, 'iso_text');
        $this->assertSame('text', $text['type']);
        $this->assertArrayNotHasKey('display_values', $text);
        $this->assertSignature($result);
    }

    public function test_null_empty_and_invalid_dates_fall_back_without_normalizing_invalid_days(): void
    {
        $result = app(ReportRunner::class)->run($this->query(), $this->owner->id);
        $date = $this->column($result, 'ordered_at')['display_values'];
        $timestamp = $this->column($result, 'shipped_at')['display_values'];
        $this->assertNull($result['rows'][0]['ordered_at']);
        $this->assertNull($result['rows'][0]['shipped_at']);
        $this->assertSame('not a date', $result['rows'][4]['ordered_at']);
        $this->assertSame('2026-02-30 08:00:00', $result['rows'][4]['shipped_at']);
        $this->assertSame('', $result['rows'][5]['ordered_at']);
        foreach (['', 'not a date'] as $invalid) {
            $this->assertArrayNotHasKey($invalid, $date);
        }
        $this->assertArrayNotHasKey('2026-02-30 08:00:00', $timestamp);
        $this->assertCount(7, $result['rows']);
    }

    public function test_saved_report_preview_and_dashboard_widget_share_result_date_display(): void
    {
        $query = $this->query();
        $report = AnalyticsReport::create(['owner_id' => $this->owner->id, 'name' => 'Orders with dates', 'query_definition' => $query, 'display' => 'table', 'visualization_settings' => []]);
        $dashboardData = $this->postJson('/analytics/api/dashboards', ['name' => 'Date table dashboard'])->assertOk()->json();
        $dashboardData['widgets'] = [['key' => 'orders', 'report_id' => $report->id, 'type' => 'report', 'tab_key' => 'main', 'x' => 0, 'y' => 0, 'w' => 12, 'h' => 8, 'settings' => [], 'click_behavior' => ['type' => 'menu']]];
        $this->putJson('/analytics/api/dashboards/'.$dashboardData['id'], $dashboardData)->assertOk();
        $dashboard = AnalyticsDashboard::findOrFail($dashboardData['id']);

        foreach ([
            ['/analytics/api/reports/preview', ['query_definition' => $query]],
            ['/analytics/api/reports/'.$report->id.'/query', []],
            ['/analytics/api/dashboards/'.$dashboard->id.'/widgets/orders/query', []],
        ] as [$url, $body]) {
            $result = $this->postJson($url, $body)->assertOk()->json();
            $this->assertSame('1405/09/08 00:00', $this->column($result, 'ordered_at')['display_values']['2026-11-29']);
            $this->assertSame('2026-11-29', $result['rows'][1]['ordered_at']);
            $this->assertSignature($result);
        }
        $this->assertSame($query, $report->refresh()->query_definition);
    }

    public function test_native_sql_uses_declared_date_types_with_aliases_even_when_first_row_is_null(): void
    {
        $query = $this->query(['mode' => 'native', 'sql' => 'SELECT id, ordered_at AS booking_day, shipped_at AS booked_time, iso_text FROM orders ORDER BY id', 'parameters' => []]);
        $result = app(ReportRunner::class)->run($query, $this->owner->id);
        $this->assertSame('date', $this->column($result, 'booking_day')['type']);
        $this->assertSame('date', $this->column($result, 'booked_time')['type']);
        $this->assertSame('1405/09/08 00:00', $this->column($result, 'booking_day')['display_values']['2026-11-29']);
        $this->assertSame('1405/09/08 13:45', $this->column($result, 'booked_time')['display_values']['2026-11-29 13:45:27']);
        $this->assertSame('text', $this->column($result, 'iso_text')['type']);
        $this->assertArrayNotHasKey('display_values', $this->column($result, 'iso_text'));
        $this->assertNull($result['rows'][0]['booking_day']);
        $this->assertSame('2026-11-29', $result['rows'][1]['booking_day']);
        $this->assertSignature($result);
        $context = ['column_key' => 'booking_day', 'row_index' => 1, 'result_signature' => $result['meta']['result_signature']];
        $options = app(DrillService::class)->options($query, $this->owner->id, $context);
        $this->assertContains('breakout:booking_day', array_column($options['actions'], 'id'));
        $breakout = app(DrillService::class)->apply($query, $this->owner->id, $context, 'breakout:booking_day')['result'];
        $this->assertSame('date', $this->column($breakout, 'booking_day')['type']);
        $this->assertSame('1405/09/08 00:00', $this->column($breakout, 'booking_day')['display_values']['2026-11-29']);
        $this->assertSame(7.0, array_sum(array_column($breakout['rows'], 'drill_count')));
        $this->assertSignature($breakout);

        $empty = app(ReportRunner::class)->run([...$query, 'sql' => 'SELECT ordered_at AS booking_day, iso_text FROM orders WHERE 1=0'], $this->owner->id);
        $this->assertSame([], $empty['rows']);
        $this->assertSame('date', $this->column($empty, 'booking_day')['type']);
        $this->assertSame('text', $this->column($empty, 'iso_text')['type']);
        $this->assertSignature($empty);
    }

    public function test_grouped_date_dimensions_and_later_projection_stages_keep_machine_buckets(): void
    {
        $query = $this->query(['mode' => 'aggregate', 'metrics' => [['key' => 'sales', 'function' => 'sum', 'field' => 'amount']], 'dimensions' => [['field' => 'ordered_at', 'grain' => 'day']], 'filters' => [['field' => 'id', 'operator' => 'between', 'value' => [2, 4]]], 'sort' => [['key' => 'ordered_at', 'direction' => 'asc']]]);
        $query['stages'] = [['mode' => 'rows', 'metrics' => [], 'dimensions' => [], 'filters' => [], 'sort' => [['key' => 'ordered_at', 'direction' => 'asc']], 'columns' => ['ordered_at', 'sales'], 'limit' => null, 'limit_explicit' => false]];
        $result = app(ReportRunner::class)->run($query, $this->owner->id);
        $this->assertSame(['2025-03-20', '2025-03-21', '2026-11-29'], array_column($result['rows'], 'ordered_at'));
        $date = $this->column($result, 'ordered_at');
        $this->assertSame('date', $date['type']);
        $this->assertSame('1403/12/30 00:00', $date['display_values']['2025-03-20']);
        $this->assertSame('1404/01/01 00:00', $date['display_values']['2025-03-21']);
        $this->assertSame([30.0, 40.0, 20.0], array_column($result['rows'], 'sales'));
        $this->assertSignature($result);
    }

    public function test_cached_results_reformat_explicit_timezone_timestamps_and_signatures_for_current_timezone(): void
    {
        $runner = app(ReportRunner::class);
        $query = $this->query();
        $fresh = $runner->run($query, $this->owner->id);
        $cached = $runner->run($query, $this->owner->id);
        $this->assertFalse($fresh['meta']['cached']);
        $this->assertTrue($cached['meta']['cached']);
        $this->assertSame($fresh['columns'], $cached['columns']);
        $this->assertSame('1403/12/30 21:00', $this->column($fresh, 'shipped_at')['display_values']['2025-03-20T21:00:00Z']);
        config(['app.timezone' => 'Asia/Tehran']);
        $shifted = $runner->run($query, $this->owner->id);
        $this->assertTrue($shifted['meta']['cached']);
        $this->assertSame('1404/01/01 00:30', $this->column($shifted, 'shipped_at')['display_values']['2025-03-20T21:00:00Z']);
        $this->assertSame($fresh['rows'], $shifted['rows']);
        $this->assertNotSame($fresh['meta']['result_signature'], $shifted['meta']['result_signature']);
        $this->assertSignature($shifted);
    }

    public function test_paginated_and_native_drill_results_display_dates_but_quick_filters_replay_raw_values(): void
    {
        $query = $this->query();
        $page = app(DrillResultPage::class)->run($query, $this->owner->id, ['page_size' => 5]);
        $this->assertSame('1405/09/08 00:00', $this->column($page, 'ordered_at')['display_values']['2026-11-29']);
        $this->assertSignature($page);
        $context = ['column_key' => 'ordered_at', 'row_index' => 1, 'kind' => 'cell', 'pagination' => $page['meta']['pagination'], 'result_signature' => $page['meta']['result_signature']];
        $options = app(DrillService::class)->options($query, $this->owner->id, $context);
        $this->assertSame('2026-11-29', $options['context']['value']);
        $this->assertSame('1405/09/08 00:00', $options['context']['display_value']);
        $filtered = app(DrillService::class)->apply($query, $this->owner->id, $context, 'filter:eq');
        $this->assertSame('2026-11-29', $filtered['query_definition']['filters'][0]['value']);
        $this->assertSame([2.0], array_column($filtered['result']['rows'], 'id'));
        $this->assertSignature($filtered['result']);

        $native = app(DrillResultPage::class)->run($this->query(['mode' => 'native', 'sql' => 'SELECT id, ordered_at AS booking_day, iso_text FROM orders ORDER BY id', 'parameters' => []]), $this->owner->id, ['page_size' => 5]);
        $this->assertSame('date', $this->column($native, 'booking_day')['type']);
        $this->assertSame('1405/09/08 00:00', $this->column($native, 'booking_day')['display_values']['2026-11-29']);
        $this->assertSame('text', $this->column($native, 'iso_text')['type']);
        $this->assertSignature($native);
    }
}
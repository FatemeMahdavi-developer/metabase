<?php

namespace Tests\Feature;

use App\Domain\Analytics\DashboardStore;
use App\Domain\Analytics\DateFilterRange;
use App\Domain\Analytics\DrillService;
use App\Domain\Analytics\DrillResultPage;
use App\Domain\Analytics\Drivers\ConnectionManager;
use App\Domain\Analytics\ReportRunner;
use App\Models\AnalyticsConnection;
use App\Models\AnalyticsDashboard;
use App\Models\AnalyticsReport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AnalyticsJalaliDateFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private AnalyticsConnection $connection;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'UTC']);
        Cache::flush();
        $this->owner = User::factory()->create();
        $this->actingAs($this->owner);
        $this->path = storage_path('framework/jalali-filter-'.bin2hex(random_bytes(6)).'.sqlite');
        $pdo = new PDO('sqlite:'.$this->path);
        $pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, ordered_at TIMESTAMP, note TEXT, amount DECIMAL)');
        $insert = $pdo->prepare('INSERT INTO orders VALUES (?, ?, ?, ?)');
        foreach ([
            [1, '2025-03-20 23:59:59', 'Old year', 10],
            [2, '2025-03-21 00:00:00', 'New year', 20],
            [3, '2025-03-21 12:30:00', 'Noon', 30],
            [4, '2026-11-29 08:00:00', '۱۴۰۵/۰۹/۰۸', 40],
            [5, '2026-11-29 17:15:00', 'Afternoon', 50],
            [6, '2026-11-30 00:00:00', 'Later page', 60],
            [7, null, 'Undated', 70],
        ] as $row) {
            $insert->execute($row);
        }
        $insert = $pdo = null;
        $this->connection = AnalyticsConnection::create(['owner_id' => $this->owner->id, 'name' => 'Jalali filter fixture', 'driver' => 'sqlite', 'configuration' => ['path' => $this->path]]);
        app(ConnectionManager::class)->sync($this->connection);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
        if (isset($this->path) && is_file($this->path)) {
            unlink($this->path);
        }
    }

    private function query(array $changes = []): array
    {
        return array_replace(['connection_id' => $this->connection->id, 'source' => 'orders', 'mode' => 'rows', 'metrics' => [], 'dimensions' => [], 'filters' => [], 'sort' => [['key' => 'id', 'direction' => 'asc']], 'joins' => [], 'expressions' => [], 'columns' => ['id', 'ordered_at', 'note', 'amount'], 'limit' => null, 'limit_explicit' => false], $changes);
    }

    private function clause(string $operator, mixed $value): array
    {
        return ['field' => 'ordered_at', 'operator' => $operator, 'value' => $value];
    }

    public static function absoluteDates(): array
    {
        return [
            'ASCII Jalali' => ['1405/09/08', '2026-11-29'],
            'Persian digits' => ['۱۴۰۵/۰۹/۰۸', '2026-11-29'],
            'Arabic digits' => ['١٤٠٥/٠٩/٠٨', '2026-11-29'],
            'Gregorian API' => ['2026-11-29', '2026-11-29'],
            'Gregorian slash' => ['2026/11/29', '2026-11-29'],
            'Gregorian Persian digits' => ['۲۰۲۶-۱۱-۲۹', '2026-11-29'],
            'Historical Gregorian remains Gregorian' => ['1405-09-08', '1405-09-08'],
        ];
    }

    #[DataProvider('absoluteDates')]
    public function test_absolute_date_validation_canonicalizes_only_date_values(string $input, string $canonical): void
    {
        $runner = app(ReportRunner::class);
        $date = $runner->validatedFilter($this->clause('eq', $input), 'date');
        $this->assertSame($canonical, $date['value']);
        $text = $runner->validatedFilter(['field' => 'note', 'operator' => 'eq', 'value' => $input], 'text');
        $this->assertSame($input, $text['value']);
        $this->assertSame($canonical, $runner->validate($this->query(['filters' => [$this->clause('eq', $input)]]), $this->owner->id)['filters'][0]['value']);
    }

    public function test_range_list_and_later_stage_filters_use_canonical_dates_and_keep_database_timestamps(): void
    {
        $runner = app(ReportRunner::class);
        foreach ([
            ['between', ['۱۴۰۳/۱۲/۳۰', '۱۴۰۴/۰۱/۰۱'], ['2025-03-20', '2025-03-21'], [1.0, 2.0, 3.0]],
            ['not_between', ['۱۴۰۳/۱۲/۳۰', '۱۴۰۴/۰۱/۰۱'], ['2025-03-20', '2025-03-21'], [4.0, 5.0, 6.0]],
            ['in', ['١٤٠٤/٠١/٠١', '۱۴۰۵/۰۹/۰۸'], ['2025-03-21', '2026-11-29'], [2.0, 3.0, 4.0, 5.0]],
            ['not_in', ['1404/01/01', '1405/09/08'], ['2025-03-21', '2026-11-29'], [1.0, 6.0]],
        ] as [$operator, $input, $canonical, $ids]) {
            $query = $this->query(['filters' => [$this->clause($operator, $input)]]);
            $validated = $runner->validate($query, $this->owner->id);
            $this->assertSame($canonical, $validated['filters'][0]['value']);
            $this->assertSame($ids, array_column($runner->run($query, $this->owner->id)['rows'], 'id'));
        }
        $stage = ['mode' => 'rows', 'metrics' => [], 'dimensions' => [], 'filters' => [$this->clause('eq', '۱۴۰۴/۰۱/۰۱')], 'sort' => [['key' => 'id', 'direction' => 'asc']], 'columns' => ['id', 'ordered_at'], 'limit' => null, 'limit_explicit' => false];
        $query = $this->query(['stages' => [$stage]]);
        $this->assertSame('2025-03-21', $runner->validate($query, $this->owner->id)['stages'][0]['filters'][0]['value']);
        $result = $runner->run($query, $this->owner->id);
        $this->assertSame([2.0, 3.0], array_column($result['rows'], 'id'));
        $this->assertSame(['2025-03-21 00:00:00', '2025-03-21 12:30:00'], array_column($result['rows'], 'ordered_at'));
    }

    public function test_saved_report_and_native_date_parameters_store_and_bind_gregorian_dates(): void
    {
        $query = $this->query(['filters' => [$this->clause('eq', '۱۴۰۵/۰۹/۰۸')]]);
        $saved = $this->postJson('/analytics/api/reports', ['name' => 'Jalali date report', 'query_definition' => $query, 'display' => 'table', 'visualization_settings' => []])
            ->assertOk()->assertJsonPath('query_definition.filters.0.value', '2026-11-29')->json();
        $this->assertSame('2026-11-29', AnalyticsReport::findOrFail($saved['id'])->query_definition['filters'][0]['value']);
        $this->postJson('/analytics/api/reports/'.$saved['id'].'/query')->assertOk()->assertJsonCount(2, 'rows')->assertJsonPath('rows.0.ordered_at', '2026-11-29 08:00:00');
        $native = $this->query(['mode' => 'native', 'sql' => 'SELECT id,ordered_at FROM orders WHERE date(ordered_at) = {{day}} ORDER BY id', 'parameters' => [['key' => 'day', 'type' => 'date', 'default' => '۱۴۰۵/۰۹/۰۸']]]);
        $runner = app(ReportRunner::class);
        $this->assertSame('2026-11-29', $runner->validate($native, $this->owner->id)['parameters'][0]['default']);
        $this->assertSame([4.0, 5.0], array_column($runner->run($native, $this->owner->id)['rows'], 'id'));
        $native['parameters'][0]['default'] = '2025-03-21';
        $this->assertSame([4.0, 5.0], array_column($runner->run($native, $this->owner->id, [['field' => 'day', 'operator' => 'eq', 'value' => '١٤٠٥/٠٩/٠٨']])['rows'], 'id'));
        $text = $this->query(['mode' => 'native', 'sql' => 'SELECT id FROM orders WHERE note = {{label}}', 'parameters' => [['key' => 'label', 'type' => 'text', 'default' => '۱۴۰۵/۰۹/۰۸']]]);
        $this->assertSame('۱۴۰۵/۰۹/۰۸', $runner->validate($text, $this->owner->id)['parameters'][0]['default']);
        $this->assertSame([4.0], array_column($runner->run($text, $this->owner->id)['rows'], 'id'));
    }

    public function test_dashboard_date_scalar_range_list_and_native_parameter_values_are_normalized(): void
    {
        $store = app(DashboardStore::class);
        $filter = ['type' => 'date', 'settings' => []];
        $binding = ['target' => 'ordered_at', 'operator' => 'between'];
        $this->assertSame(['2025-03-20', '2025-03-21', true], $store->dateParameterRange(['kind' => 'date_range', 'from' => '۱۴۰۳/۱۲/۳۰', 'to' => '١٤٠٤/٠١/٠١', 'exclude' => true]));
        $single = $store->parameterFilter($filter, $binding, '۱۴۰۵/۰۹/۰۸');
        $this->assertSame('between', $single['operator']);
        $this->assertSame(['2026-11-29', '2026-11-29'], $single['value']);
        $range = $store->parameterFilter($filter, $binding, ['kind' => 'date_range', 'from' => '1403/12/30', 'to' => '1404/01/01']);
        $this->assertSame(['2025-03-20', '2025-03-21'], $range['value']);
        $list = $store->parameterFilter($filter, [...$binding, 'operator' => 'in'], ['۱۴۰۴/۰۱/۰۱', '١٤٠٥/٠٩/٠٨']);
        $this->assertSame(['2025-03-21', '2026-11-29'], $list['value']);
        $native = $store->parameterFilter($filter, ['target' => 'day', 'operator' => 'eq'], '۱۴۰۵/۰۹/۰۸', true);
        $this->assertSame('2026-11-29', $native['value']);
    }

    public function test_dashboard_widget_queries_apply_jalali_filter_values_and_keep_saved_defaults_canonical(): void
    {
        $report = AnalyticsReport::create(['owner_id' => $this->owner->id, 'name' => 'Dated orders', 'query_definition' => $this->query(), 'display' => 'table', 'visualization_settings' => []]);
        $dashboardData = $this->postJson('/analytics/api/dashboards', ['name' => 'Jalali dashboard filters'])->assertOk()->json();
        $dashboardData['widgets'] = [['key' => 'orders', 'report_id' => $report->id, 'type' => 'report', 'tab_key' => 'main', 'x' => 0, 'y' => 0, 'w' => 12, 'h' => 8, 'settings' => [], 'click_behavior' => ['type' => 'menu']]];
        $dashboardData['filters'] = [['key' => 'period', 'label' => 'Period', 'type' => 'date', 'required' => false, 'default_value' => ['kind' => 'date_range', 'from' => '۱۴۰۳/۱۲/۳۰', 'to' => '۱۴۰۴/۰۱/۰۱'], 'settings' => [], 'bindings' => [['widget_key' => 'orders', 'target' => 'ordered_at', 'operator' => 'between']]]];
        $this->putJson('/analytics/api/dashboards/'.$dashboardData['id'], $dashboardData)->assertOk();
        $dashboard = AnalyticsDashboard::findOrFail($dashboardData['id']);
        $this->assertSame(['kind' => 'date_range', 'from' => '2025-03-20', 'to' => '2025-03-21'], $dashboard->filters()->firstOrFail()->default_value);
        $url = '/analytics/api/dashboards/'.$dashboard->id.'/widgets/orders/query';
        $this->postJson($url, [])->assertOk()->assertJsonCount(3, 'rows');
        $response = $this->postJson($url, ['parameters' => ['period' => '۱۴۰۵/۰۹/۰۸']])->assertOk()->assertJsonCount(2, 'rows');
        $this->assertSame([4, 5], array_column($response->json('rows'), 'id'));
        $this->assertSame(['kind' => 'date_range', 'from' => '2025-03-20', 'to' => '2025-03-21'], $dashboard->filters()->firstOrFail()->default_value);
        foreach ([
            ['۱۴۰۵/۰۹/۰۸', 'eq', '2026-11-29', 2],
            [['۱۴۰۴/۰۱/۰۱', '١٤٠٥/٠٩/٠٨'], 'in', ['2025-03-21', '2026-11-29'], 4],
        ] as [$input, $operator, $canonical, $count]) {
            $snapshot = $this->getJson('/analytics/api/dashboards/'.$dashboard->id)->assertOk()->json();
            $snapshot['filters'][0]['default_value'] = $input;
            $snapshot['filters'][0]['bindings'][0]['operator'] = $operator;
            $this->putJson('/analytics/api/dashboards/'.$dashboard->id, $snapshot)->assertOk();
            $this->assertSame($canonical, $dashboard->filters()->firstOrFail()->default_value);
            $this->postJson($url, [])->assertOk()->assertJsonCount($count, 'rows');
        }
    }

    public function test_remote_page_search_accepts_displayed_jalali_date_and_datetime_in_all_digit_sets(): void
    {
        $pages = app(DrillResultPage::class);
        foreach ([
            ['1404/01/01', [2.0, 3.0]],
            ['۱۴۰۴/۰۱/۰۱ ۱۲:۳۰', [3.0]],
            ['١٤٠٥/٠٩/٠٩', [6.0]],
            ['2025-03-21', [2.0, 3.0]],
            ['Later page', [6.0]],
        ] as [$search, $ids]) {
            $result = $pages->run($this->query(), $this->owner->id, ['page_size' => 5, 'search' => $search]);
            $this->assertSame($ids, array_column($result['rows'], 'id'), 'Search failed: '.$search);
            $this->assertSame(count($ids), $result['meta']['pagination']['total']);
            $this->assertSame($search, $result['meta']['pagination']['search']);
        }
    }

    public function test_date_sort_remains_chronological_across_jalali_new_year_in_structured_and_native_pages(): void
    {
        $queries = [
            $this->query(['filters' => [$this->clause('not_null', null)]]),
            $this->query(['mode' => 'native', 'sql' => 'SELECT id,ordered_at FROM orders WHERE ordered_at IS NOT NULL', 'parameters' => []]),
        ];
        foreach ($queries as $query) {
            foreach (['asc' => [1.0, 2.0, 3.0, 4.0, 5.0, 6.0], 'desc' => [6.0, 5.0, 4.0, 3.0, 2.0, 1.0]] as $direction => $ids) {
                $result = app(DrillResultPage::class)->run($query, $this->owner->id, ['page_size' => 100, 'sort' => ['key' => 'ordered_at', 'direction' => $direction]]);
                $this->assertSame($ids, array_column($result['rows'], 'id'));
                $column = collect($result['columns'])->firstWhere('key', 'ordered_at');
                $this->assertSame('1403/12/30 23:59', $column['display_values']['2025-03-20 23:59:59']);
                $this->assertSame('1404/01/01 00:00', $column['display_values']['2025-03-21 00:00:00']);
                $row = collect($result['rows'])->firstWhere('id', 1.0);
                $this->assertSame('2025-03-20 23:59:59', $row['ordered_at']);
                $this->assertStringContainsString('ORDER BY julianday("analytics_drill_page"."ordered_at") '.strtoupper($direction), $result['sql']);
            }
        }
    }

    public function test_invalid_jalali_dates_and_reversed_ranges_are_rejected_without_normalization(): void
    {
        $runner = app(ReportRunner::class);
        foreach (['۱۴۰۴/۱۳/۰۱', '1404/01/32', '1404/07/31', '1404/00/01', 'not-a-date'] as $invalid) {
            try {
                $runner->validate($this->query(['filters' => [$this->clause('eq', $invalid)]]), $this->owner->id);
                $this->fail('An invalid Jalali date was accepted: '.$invalid);
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }
        try {
            $runner->validate($this->query(['filters' => [$this->clause('between', ['1404/01/01', '1403/12/30'])]]), $this->owner->id);
            $this->fail('A reversed Jalali range was accepted.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    public function test_relative_month_quarter_year_and_week_ranges_use_the_jalali_calendar(): void
    {
        CarbonImmutable::setTestNow('2025-03-25 12:00:00 UTC');
        $ranges = app(DateFilterRange::class);
        foreach ([
            ['month', 'current', false, ['2025-03-21', '2025-04-20']],
            ['quarter', 'current', false, ['2025-03-21', '2025-06-21']],
            ['year', 'current', false, ['2025-03-21', '2026-03-20']],
            ['week', 'current', false, ['2025-03-22', '2025-03-28']],
            ['month', 'past', false, ['2025-02-19', '2025-03-20']],
            ['year', 'past', false, ['2024-03-20', '2025-03-20']],
            ['month', 'past', true, ['2025-02-19', '2025-04-20']],
            ['month', 'future', false, ['2025-04-21', '2025-05-21']],
        ] as [$unit, $direction, $include, $expected]) {
            $descriptor = ['unit' => $unit, 'amount' => 1, 'direction' => $direction, 'include_current' => $include];
            $this->assertSame($expected, $ranges->relativeRange($descriptor), $unit.' '.$direction);
            $this->assertSame([...$expected, false], app(DashboardStore::class)->dateParameterRange(['kind' => 'relative_date', ...$descriptor]));
        }
        CarbonImmutable::setTestNow('2025-03-20 12:00:00 UTC');
        $this->assertSame(['2025-02-19', '2025-03-20'], $ranges->relativeRange(['unit' => 'month', 'amount' => 1, 'direction' => 'current']));
        $this->assertSame(['2024-03-20', '2025-03-20'], $ranges->relativeRange(['unit' => 'year', 'amount' => 1, 'direction' => 'current']));
    }

    public function test_symbolic_current_month_filters_recompute_at_nowruz_without_saving_fixed_dates(): void
    {
        $descriptor = ['unit' => 'month', 'amount' => 1, 'direction' => 'current', 'include_current' => false];
        $filter = ['field' => 'ordered_at', 'operator' => 'between', 'value' => null, 'relative_date' => $descriptor];
        $query = $this->query(['filters' => [$filter]]);
        $runner = app(ReportRunner::class);
        CarbonImmutable::setTestNow('2025-03-20 12:00:00 UTC');
        $this->assertSame([1.0], array_column($runner->run($query, $this->owner->id)['rows'], 'id'));
        CarbonImmutable::setTestNow('2025-03-21 12:00:00 UTC');
        $result = $runner->run($query, $this->owner->id);
        $this->assertSame([2.0, 3.0], array_column($result['rows'], 'id'));
        $this->assertFalse($result['meta']['cached']);
        $this->assertSame($descriptor, $runner->validate($query, $this->owner->id)['filters'][0]['relative_date']);
        $this->assertNull($runner->validate($query, $this->owner->id)['filters'][0]['value']);
    }

    public function test_recurring_month_quarter_and_weekday_filters_use_jalali_parts_across_years_and_native_sql(): void
    {
        $pdo = new PDO('sqlite:'.$this->path);
        $insert = $pdo->prepare('INSERT INTO orders VALUES (?, ?, ?, ?)');
        foreach ([
            [8, '2025-04-20 23:59:59', 'Farvardin end', 80],
            [9, '2025-04-21 00:00:00', 'Ordibehesht', 90],
            [10, '2026-03-21 12:00:00', 'Next Farvardin', 100],
            [11, '2026-01-15 12:00:00', 'Dey', 110],
            [12, '2025-03-22 11:00:00', 'Saturday', 120],
            [13, '2025-06-21 23:59:59', 'Khordad end', 130],
            [14, '2025-06-22 00:00:00', 'Tir', 140],
            [15, '2025-03-23 11:00:00', 'Sunday', 150],
        ] as $row) {
            $insert->execute($row);
        }
        $insert = $pdo = null;
        $runner = app(ReportRunner::class);
        foreach ([
            ['month', [1], [2.0, 3.0, 8.0, 10.0, 12.0, 15.0]],
            ['quarter', [1], [2.0, 3.0, 8.0, 9.0, 10.0, 12.0, 13.0, 15.0]],
            ['day_of_week', [1], [10.0, 12.0, 13.0]],
        ] as [$part, $values, $ids]) {
            $filter = ['field' => 'ordered_at', 'operator' => 'in', 'date_part' => $part, 'value' => $values];
            $this->assertSame($ids, array_column($runner->run($this->query(['filters' => [$filter]]), $this->owner->id)['rows'], 'id'), $part);
            $stage = ['mode' => 'rows', 'metrics' => [], 'dimensions' => [], 'filters' => [$filter], 'sort' => [['key' => 'id', 'direction' => 'asc']], 'columns' => ['id', 'ordered_at'], 'limit' => null, 'limit_explicit' => false];
            $this->assertSame($ids, array_column($runner->run($this->query(['stages' => [$stage]]), $this->owner->id)['rows'], 'id'), $part.' output stage');
        }
        $native = $this->query(['mode' => 'native', 'sql' => 'SELECT id,ordered_at FROM orders ORDER BY id', 'parameters' => []]);
        $filtered = app(DrillService::class)->apply($native, $this->owner->id, ['column_key' => 'ordered_at', 'row_index' => null], 'filter:custom', [], ['operator' => 'in', 'date_part' => 'month', 'value' => [1]]);
        $this->assertSame([2.0, 3.0, 8.0, 10.0, 12.0, 15.0], array_column($filtered['result']['rows'], 'id'));
        $this->assertSame('number', $filtered['query_definition']['parameters'][0]['type']);
        $this->assertSame(1, $filtered['query_definition']['parameters'][0]['default']);
    }
}
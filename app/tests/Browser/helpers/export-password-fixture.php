<?php

// Run only against a separate browser-test SQLite database, never panel data.
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
throw_unless(getenv('ANALYTICS_EXPORT_BROWSER_FIXTURE') === '1' && config('database.default') === 'sqlite'
    && str_contains(config('database.connections.sqlite.database'), 'export-browser-'), RuntimeException::class, 'Use an isolated export browser-test database.');
$user = App\Models\User::firstOrCreate(['email' => 'admin@example.com'], ['name' => 'Export test admin', 'password' => Illuminate\Support\Facades\Hash::make('Browser-test-login!')]);
$dashboard = App\Models\AnalyticsDashboard::firstOrCreate(['owner_id' => $user->id, 'name' => 'داشبورد آزمایش خروجی'], ['settings' => []]);
$dashboard->tabs()->firstOrCreate(['key' => 'test-tab'], ['name' => 'نمونه', 'position' => 0]);
$dashboard->widgets()->updateOrCreate(['key' => 'test-text'], [
    'tab_key' => 'test-tab', 'type' => 'text', 'x' => 0, 'y' => 0, 'w' => 12, 'h' => 5,
    'settings' => ['title' => 'گزارش فروش'], 'content' => 'متن فارسی برای بررسی خروجی CSV', 'click_behavior' => [],
]);
$connection = App\Models\AnalyticsConnection::firstOrCreate(['owner_id' => $user->id, 'name' => 'Export browser fixture'], [
    'driver' => 'pgsql',
    'configuration' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 'export_fixture', 'username' => 'fixture'],
    'catalog' => [['key' => 'public.sales', 'label' => 'Sales', 'schema' => 'public', 'kind' => 'base table', 'fields' => [
        ['key' => 'category', 'label' => 'دسته‌بندی', 'type' => 'text', 'nullable' => false, 'primary' => false, 'relation' => null],
        ['key' => 'amount', 'label' => 'فروش', 'type' => 'number', 'nullable' => false, 'primary' => false, 'relation' => null],
    ]]],
]);
// Only query-result responses are mocked in the browser. The report records,
// cards, password settings and encrypted download endpoint are real.
foreach (['bar' => 'نمودار فروش آزمایشی', 'table' => 'جدول فروش آزمایشی'] as $display => $name) {
    $report = App\Models\AnalyticsReport::firstOrCreate(['owner_id' => $user->id, 'name' => $name], [
        'query_definition' => ['connection_id' => $connection->id, 'source' => 'public.sales', 'mode' => 'aggregate',
            'metrics' => [['key' => 'sales', 'function' => 'sum', 'field' => 'amount', 'label' => 'فروش']],
            'dimensions' => [['field' => 'category']], 'filters' => [], 'sort' => [], 'joins' => [], 'limit' => null],
        'display' => $display, 'visualization_settings' => [],
    ]);
    $dashboard->widgets()->firstOrCreate(['key' => 'test-'.$display], [
        'tab_key' => 'test-tab', 'type' => 'report', 'report_id' => $report->id,
        'x' => $display === 'bar' ? 0 : 12, 'y' => 5, 'w' => 12, 'h' => 8,
        'settings' => [], 'click_behavior' => [],
    ]);
}
echo json_encode(['dashboard_id' => $dashboard->id]);

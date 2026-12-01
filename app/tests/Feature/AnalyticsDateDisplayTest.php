<?php

namespace Tests\Feature;

use App\Filament\Resources\AnalyticsConnectionResource\Pages\ListAnalyticsConnections;
use App\Filament\Resources\AnalyticsDashboardResource\Pages\ListAnalyticsDashboards;
use App\Filament\Resources\AnalyticsFolderResource\Pages\ListAnalyticsFolderItems;
use App\Filament\Resources\AnalyticsFolderResource\Pages\ListAnalyticsFolders;
use App\Filament\Resources\AnalyticsReportResource\Pages\ListAnalyticsReports;
use App\Models\AnalyticsCollectionItem;
use App\Models\AnalyticsConnection;
use App\Models\AnalyticsDashboard;
use App\Models\AnalyticsDashboardRevision;
use App\Models\AnalyticsFolder;
use App\Models\AnalyticsReport;
use App\Models\User;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AnalyticsDateDisplayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local', 'app.timezone' => 'UTC']);
        $this->app->setLocale('en');
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }

    public static function displayLocales(): array
    {
        return [
            'English locale' => ['en', '1405/09/08 13:45', '1403/12/30 23:59', '1404/01/01 00:00'],
            'Persian locale' => ['fa', '1405/09/08 13:45', '1403/12/30 23:59', '1404/01/01 00:00'],
        ];
    }

    #[DataProvider('displayLocales')]
    public function test_all_native_analytics_date_columns_render_jalali_and_still_sort_by_database_dates(string $locale, string $newDate, string $oldDate, string $newYear): void
    {
        $this->app->setLocale($locale);
        $owner = auth()->user();
        $older = ['created_at' => '2025-03-20 23:59:00', 'updated_at' => '2025-03-20 23:59:00'];
        $newer = ['created_at' => '2026-11-29 13:45:27', 'updated_at' => '2026-11-29 13:45:27'];
        $folder = AnalyticsFolder::create(['owner_id' => $owner->id, 'name' => 'Date collection', ...$newer]);
        $oldFolder = AnalyticsFolder::create(['owner_id' => $owner->id, 'name' => 'Older collection', ...$older]);
        $report = AnalyticsReport::create(['owner_id' => $owner->id, 'folder_id' => $folder->id, 'name' => 'Dated report', 'query_definition' => [], 'display' => 'table', 'visualization_settings' => [], ...$newer]);
        $oldReport = AnalyticsReport::create(['owner_id' => $owner->id, 'folder_id' => $folder->id, 'name' => 'Older report', 'query_definition' => [], 'display' => 'table', 'visualization_settings' => [], ...$older]);
        $dashboard = AnalyticsDashboard::create(['owner_id' => $owner->id, 'folder_id' => $folder->id, 'name' => 'Dated dashboard', 'settings' => [], ...$newer]);
        $oldDashboard = AnalyticsDashboard::create(['owner_id' => $owner->id, 'name' => 'Older dashboard', 'settings' => [], ...$older]);
        $connection = AnalyticsConnection::create(['owner_id' => $owner->id, 'name' => 'Dated source', 'driver' => 'pgsql', 'configuration' => ['host' => 'localhost', 'port' => 5432, 'database' => 'dated_source', 'username' => 'postgres'], 'synced_at' => $newer['updated_at']]);
        $oldConnection = AnalyticsConnection::create(['owner_id' => $owner->id, 'name' => 'Older source', 'driver' => 'pgsql', 'configuration' => ['host' => 'localhost', 'port' => 5432, 'database' => 'older_source', 'username' => 'postgres'], 'synced_at' => $older['updated_at']]);

        foreach ([
            [ListAnalyticsReports::class, 'updated_at', $report, $oldReport],
            [ListAnalyticsDashboards::class, 'updated_at', $dashboard, $oldDashboard],
            [ListAnalyticsFolders::class, 'updated_at', $folder, $oldFolder],
            [ListAnalyticsConnections::class, 'synced_at', $connection, $oldConnection],
        ] as [$page, $column, $record, $oldRecord]) {
            $record->refresh();
            $attributes = $record->getAttributes();
            $serialization = $record->toArray();
            Livewire::test($page)
                ->assertSuccessful()
                ->assertTableColumnFormattedStateSet($column, $newDate, $record)
                ->assertTableColumnFormattedStateSet($column, $oldDate, $oldRecord)
                ->assertSee($newDate)
                ->sortTable($column, 'asc')
                ->assertCanSeeTableRecords([$oldRecord, $record], inOrder: true)
                ->sortTable($column, 'desc')
                ->assertCanSeeTableRecords([$record, $oldRecord], inOrder: true);
            $this->assertSame($attributes, $record->getAttributes());
            $this->assertSame($serialization, $record->toArray());
            $this->assertSame('2026-11-29T13:45:27.000000Z', $record->toArray()[$column]);
            $this->assertInstanceOf(CarbonInterface::class, $record->getAttribute($column));
            $this->assertFalse($record->isDirty());
        }

        $items = AnalyticsCollectionItem::fromFolder($folder, $owner->id)->get();
        $item = $items->firstWhere('id', 'report:'.$report->id);
        $oldItem = $items->firstWhere('id', 'report:'.$oldReport->id);
        Livewire::test(ListAnalyticsFolderItems::class, ['record' => $folder->id])
            ->assertTableColumnFormattedStateSet('updated_at', $newDate, $item)
            ->assertSee($newDate)
            ->sortTable('updated_at', 'asc')
            ->assertCanSeeTableRecords([$oldItem, $item], inOrder: true)
            ->sortTable('updated_at', 'desc')
            ->assertCanSeeTableRecords([$item, $oldItem], inOrder: true);
        $this->assertSame('2026-11-29 13:45:27', $report->refresh()->getRawOriginal('updated_at'));
    }

    public function test_missing_dates_stay_empty_and_unsynced_sources_keep_their_placeholder(): void
    {
        $owner = auth()->user();
        $folder = AnalyticsFolder::create(['owner_id' => $owner->id, 'name' => 'Undated collection']);
        $report = AnalyticsReport::create(['owner_id' => $owner->id, 'folder_id' => $folder->id, 'name' => 'Undated report', 'query_definition' => [], 'display' => 'table', 'visualization_settings' => []]);
        $dashboard = AnalyticsDashboard::create(['owner_id' => $owner->id, 'name' => 'Undated dashboard', 'settings' => []]);
        $connection = AnalyticsConnection::create(['owner_id' => $owner->id, 'name' => 'Unsynced source', 'driver' => 'pgsql', 'configuration' => ['host' => 'localhost', 'port' => 5432, 'database' => 'unsynced_source', 'username' => 'postgres'], 'synced_at' => null]);

        foreach ([
            [ListAnalyticsReports::class, $report],
            [ListAnalyticsDashboards::class, $dashboard],
            [ListAnalyticsFolders::class, $folder],
        ] as [$page, $record]) {
            DB::table($record->getTable())->where('id', $record->id)->update(['updated_at' => null]);
            Livewire::test($page)->assertTableColumnFormattedStateSet('updated_at', null, $record->refresh());
            $this->assertNull($record->updated_at);
        }
        $item = AnalyticsCollectionItem::fromFolder($folder, $owner->id)->firstOrFail();
        Livewire::test(ListAnalyticsFolderItems::class, ['record' => $folder->id])
            ->assertTableColumnFormattedStateSet('updated_at', null, $item);
        Livewire::test(ListAnalyticsConnections::class)
            ->assertTableColumnFormattedStateSet('synced_at', null, $connection)
            ->assertSee(__('analytics.connections.table.never'));
        $this->assertNull($connection->refresh()->synced_at);
    }

    public function test_filament_date_column_respects_the_configured_timezone_without_changing_storage(): void
    {
        $report = AnalyticsReport::create(['owner_id' => auth()->id(), 'name' => 'Timezone report', 'query_definition' => [], 'display' => 'table', 'visualization_settings' => [], 'created_at' => '2025-03-20 21:00:00', 'updated_at' => '2025-03-20 21:00:00']);
        $original = $report->refresh()->getAttributes();
        config(['app.timezone' => 'Asia/Tehran']);

        Livewire::test(ListAnalyticsReports::class)
            ->assertTableColumnFormattedStateSet('updated_at', '1404/01/01 00:30', $report)
            ->assertSee('1404/01/01 00:30');

        $this->assertSame($original, $report->getAttributes());
        $this->assertFalse($report->isDirty());
        $this->assertSame('2025-03-20T21:00:00.000000Z', $report->toArray()['updated_at']);
    }

    #[DataProvider('displayLocales')]
    public function test_dashboard_revisions_provide_localized_jalali_display_and_keep_original_api_dates(string $locale, string $newDate, string $oldDate, string $newYear): void
    {
        $this->app->setLocale($locale);
        $dashboard = AnalyticsDashboard::create(['owner_id' => auth()->id(), 'name' => 'Revision dates', 'settings' => []]);
        foreach ([1 => '2025-03-20 23:59:00', 2 => '2025-03-21 00:00:00', 3 => '2026-11-29 13:45:27'] as $version => $date) {
            AnalyticsDashboardRevision::create(['dashboard_id' => $dashboard->id, 'created_by' => auth()->id(), 'version' => $version, 'snapshot' => [], 'created_at' => $date]);
        }

        $this->getJson('/analytics/api/dashboards/'.$dashboard->id.'/revisions')
            ->assertOk()
            ->assertJsonCount(3)
            ->assertJsonPath('0.created_at', '2026-11-29T13:45:27.000000Z')
            ->assertJsonPath('0.created_at_display', $newDate)
            ->assertJsonPath('1.created_at', '2025-03-21T00:00:00.000000Z')
            ->assertJsonPath('1.created_at_display', $newYear)
            ->assertJsonPath('2.created_at', '2025-03-20T23:59:00.000000Z')
            ->assertJsonPath('2.created_at_display', $oldDate);
    }

    public function test_revision_display_respects_timezone_and_preserves_the_original_timestamp(): void
    {
        $dashboard = AnalyticsDashboard::create(['owner_id' => auth()->id(), 'name' => 'Revision timezone', 'settings' => []]);
        $revision = AnalyticsDashboardRevision::create(['dashboard_id' => $dashboard->id, 'created_by' => auth()->id(), 'version' => 1, 'snapshot' => [], 'created_at' => '2025-03-20 21:00:00']);
        config(['app.timezone' => 'Asia/Tehran']);

        $this->getJson('/analytics/api/dashboards/'.$dashboard->id.'/revisions')
            ->assertOk()
            ->assertJsonPath('0.created_at', '2025-03-20T21:00:00.000000Z')
            ->assertJsonPath('0.created_at_display', '1404/01/01 00:30');
        $this->assertSame('2025-03-20 21:00:00', $revision->refresh()->getRawOriginal('created_at'));
    }
}

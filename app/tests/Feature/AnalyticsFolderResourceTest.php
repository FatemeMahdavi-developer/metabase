<?php

namespace Tests\Feature;

use App\Filament\Pages\AnalyticsDashboardEditor;
use App\Filament\Pages\AnalyticsReportEditor;
use App\Filament\Resources\AnalyticsDashboardResource;
use App\Filament\Resources\AnalyticsDashboardResource\Pages\ListAnalyticsDashboards;
use App\Filament\Resources\AnalyticsFolderResource;
use App\Filament\Resources\AnalyticsFolderResource\Pages\ListAnalyticsFolderItems;
use App\Filament\Resources\AnalyticsFolderResource\Pages\ListAnalyticsFolders;
use App\Filament\Resources\AnalyticsReportResource;
use App\Filament\Resources\AnalyticsReportResource\Pages\ListAnalyticsReports;
use App\Models\AnalyticsDashboard;
use App\Models\AnalyticsFolder;
use App\Models\AnalyticsReport;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class AnalyticsFolderResourceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local']);
        $this->owner = User::factory()->create();
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }

    private function folder(string $name, ?User $owner = null): AnalyticsFolder
    {
        return AnalyticsFolder::create(['owner_id' => ($owner ?? $this->owner)->id, 'name' => $name]);
    }

    private function report(string $name, ?AnalyticsFolder $folder = null, ?User $owner = null): AnalyticsReport
    {
        return AnalyticsReport::create([
            'owner_id' => ($owner ?? $this->owner)->id, 'folder_id' => $folder?->id, 'name' => $name,
            'query_definition' => [], 'display' => 'table', 'visualization_settings' => [],
        ]);
    }

    private function dashboard(string $name, ?AnalyticsFolder $folder = null, ?User $owner = null): AnalyticsDashboard
    {
        return AnalyticsDashboard::create([
            'owner_id' => ($owner ?? $this->owner)->id, 'folder_id' => $folder?->id,
            'name' => $name, 'settings' => [],
        ]);
    }

    public function test_collection_list_has_a_native_resource_route_navigation_and_owner_scoped_search(): void
    {
        $alpha = $this->folder('Alpha operations');
        $beta = $this->folder('Beta sales');
        $foreign = $this->folder('Alpha private', User::factory()->create());

        $this->assertSame('/admin/analytics/collections', parse_url(AnalyticsFolderResource::getUrl(), PHP_URL_PATH));
        $navigation = AnalyticsFolderResource::getNavigationItems();
        $this->assertCount(1, $navigation);
        $this->assertSame(__('analytics.navigation.folders'), $navigation[0]->getLabel());
        $this->assertSame(AnalyticsFolderResource::getUrl(), $navigation[0]->getUrl());
        $this->get(AnalyticsFolderResource::getUrl())->assertOk()->assertSee('fi-sidebar', false)->assertDontSee('id="analytics-studio"', false);

        Livewire::test(ListAnalyticsFolders::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$alpha, $beta], inOrder: true)
            ->assertCanNotSeeTableRecords([$foreign])
            ->searchTable('Alpha')
            ->assertCanSeeTableRecords([$alpha])
            ->assertCanNotSeeTableRecords([$beta, $foreign]);
    }

    public function test_create_validates_the_collection_name_and_forces_the_authenticated_owner(): void
    {
        $component = Livewire::test(ListAnalyticsFolders::class)
            ->callAction('create', data: ['name' => ''])
            ->assertHasActionErrors(['name' => 'required']);
        $this->assertDatabaseCount('analytics_folders', 0);

        $component->callAction('create', data: ['name' => str_repeat('a', 101)])
            ->assertHasActionErrors(['name' => 'max']);
        $this->assertDatabaseCount('analytics_folders', 0);

        $other = User::factory()->create();
        $component->callAction('create', data: ['name' => 'Operations collection', 'owner_id' => $other->id])
            ->assertHasNoActionErrors();
        $folder = AnalyticsFolder::where('name', 'Operations collection')->firstOrFail();
        $this->assertSame($this->owner->id, $folder->owner_id);
        $component->assertCanSeeTableRecords([$folder]);
    }

    public function test_collections_created_by_existing_report_and_dashboard_actions_appear_in_the_new_list(): void
    {
        foreach ([ListAnalyticsReports::class => 'Report quick collection', ListAnalyticsDashboards::class => 'Dashboard quick collection'] as $page => $name) {
            Livewire::test($page)->callAction('createFolder', data: ['name' => $name])->assertHasNoActionErrors();
        }

        $folders = AnalyticsFolder::where('owner_id', $this->owner->id)->orderBy('name')->get();
        $this->assertCount(2, $folders);
        Livewire::test(ListAnalyticsFolders::class)->assertCanSeeTableRecords($folders);
        $this->assertSame($folders->pluck('name', 'id')->all(), AnalyticsReportResource::folders());
        $this->assertSame($folders->pluck('name', 'id')->all(), AnalyticsDashboardResource::folders());
    }

    public function test_collection_rename_updates_existing_pickers_without_changing_ownership_or_membership(): void
    {
        $folder = $this->folder('Before rename');
        $report = $this->report('Assigned report', $folder);
        $dashboard = $this->dashboard('Assigned dashboard', $folder);
        $other = User::factory()->create();

        $component = Livewire::test(ListAnalyticsFolders::class)
            ->callTableAction('edit', $folder, data: ['name' => '', 'owner_id' => $other->id])
            ->assertHasTableActionErrors(['name' => 'required']);
        $this->assertSame('Before rename', $folder->refresh()->name);

        $component->callTableAction('edit', $folder, data: ['name' => str_repeat('a', 101)])
            ->assertHasTableActionErrors(['name' => 'max']);
        $component->callTableAction('edit', $folder, data: ['name' => 'After rename', 'owner_id' => $other->id])
            ->assertHasNoTableActionErrors();

        $this->assertSame('After rename', $folder->refresh()->name);
        $this->assertSame($this->owner->id, $folder->owner_id);
        $this->assertSame($folder->id, $report->refresh()->folder_id);
        $this->assertSame($folder->id, $dashboard->refresh()->folder_id);
        foreach ([AnalyticsReportResource::class, AnalyticsDashboardResource::class] as $resource) {
            $this->assertSame('After rename', $resource::folders()[$folder->id]);
        }
        Livewire::test(ListAnalyticsReports::class)->filterTable('folder_id', $folder->id)->assertCanSeeTableRecords([$report]);
        Livewire::test(ListAnalyticsDashboards::class)->filterTable('folder_id', $folder->id)->assertCanSeeTableRecords([$dashboard]);
    }

    public function test_collection_counts_and_links_include_only_the_current_owners_records(): void
    {
        $folder = $this->folder('Counted collection');
        $other = User::factory()->create();
        $report = $this->report('Visible report', $folder);
        $dashboard = $this->dashboard('Visible dashboard', $folder);
        $foreignReport = $this->report('Foreign report', $folder, $other);
        $foreignDashboard = $this->dashboard('Foreign dashboard', $folder, $other);
        $unfiledReport = $this->report('Unfiled report');
        $unfiledDashboard = $this->dashboard('Unfiled dashboard');
        $filters = ['tableFilters' => ['folder_id' => ['value' => $folder->id]]];

        Livewire::test(ListAnalyticsFolders::class)
            ->assertTableColumnStateSet('reports_count', 1, $folder->id)
            ->assertTableColumnStateSet('dashboards_count', 1, $folder->id)
            ->assertTableActionHasUrl('contents', AnalyticsFolderResource::getUrl('contents', ['record' => $folder]), $folder)
            ->assertTableActionDoesNotExist('reports')
            ->assertTableActionDoesNotExist('dashboards');

        Livewire::withQueryParams($filters)->test(ListAnalyticsReports::class)
            ->assertCanSeeTableRecords([$report])
            ->assertCanNotSeeTableRecords([$foreignReport, $unfiledReport]);
        Livewire::withQueryParams($filters)->test(ListAnalyticsDashboards::class)
            ->assertCanSeeTableRecords([$dashboard])
            ->assertCanNotSeeTableRecords([$foreignDashboard, $unfiledDashboard]);
    }

    public function test_deleting_a_collection_preserves_its_reports_and_dashboards_and_other_collections(): void
    {
        $folder = $this->folder('Delete collection');
        $otherFolder = $this->folder('Keep collection');
        $report = $this->report('Keep report', $folder);
        $dashboard = $this->dashboard('Keep dashboard', $folder);
        $otherReport = $this->report('Other assigned report', $otherFolder);

        Livewire::test(ListAnalyticsFolders::class)->callTableAction('delete', $folder)->assertHasNoTableActionErrors();

        $this->assertModelMissing($folder);
        $this->assertNull($report->refresh()->folder_id);
        $this->assertNull($dashboard->refresh()->folder_id);
        $this->assertSame($otherFolder->id, $otherReport->refresh()->folder_id);
        $this->assertModelExists($otherFolder);
        $this->assertSame('Keep report', $report->name);
        $this->assertSame('Keep dashboard', $dashboard->name);
        $this->assertArrayNotHasKey($folder->id, AnalyticsReportResource::folders());
    }

    public function test_foreign_collection_actions_cannot_be_forged_or_transfer_ownership(): void
    {
        $foreign = $this->folder('Private collection', User::factory()->create());
        $before = $foreign->fresh()->getRawOriginal();
        $this->assertFalse(AnalyticsFolderResource::canEdit($foreign));
        $this->assertFalse(AnalyticsFolderResource::canDelete($foreign));

        Livewire::test(ListAnalyticsFolders::class)
            ->assertCanNotSeeTableRecords([$foreign])
            ->assertTableActionHidden('edit', $foreign)
            ->assertTableActionHidden('delete', $foreign)
            ->call('mountTableAction', 'edit', (string) $foreign->id)
            ->assertSet('mountedTableActions', [])
            ->call('callMountedTableAction')
            ->call('mountTableAction', 'delete', (string) $foreign->id)
            ->assertSet('mountedTableActions', [])
            ->call('callMountedTableAction');

        $this->assertSame($before, $foreign->refresh()->getRawOriginal());
        $this->assertDatabaseMissing('analytics_folders', ['name' => 'Taken over']);
    }

    public function test_collection_resource_is_protected_by_panel_authentication(): void
    {
        $folder = $this->folder('Only authenticated users');
        $url = AnalyticsFolderResource::getUrl();
        Filament::auth()->logout();
        $this->get($url)->assertRedirect(Filament::getLoginUrl());
        $this->get(AnalyticsFolderResource::getUrl('contents', ['record' => $folder]))->assertRedirect(Filament::getLoginUrl());
        $this->assertFalse(AnalyticsFolderResource::canEdit($folder));
        $this->assertFalse(AnalyticsFolderResource::canDelete($folder));
        $this->assertFalse(AnalyticsFolderResource::getEloquentQuery()->whereKey($folder)->exists());
    }

    public function test_collection_contents_use_one_native_table_with_types_distinct_keys_and_editor_links(): void
    {
        $folder = $this->folder('Mixed collection');
        $report = $this->report('Quarterly revenue', $folder);
        $dashboard = $this->dashboard('Sales overview', $folder);
        $report->update(['description' => 'Saved report description']);
        $dashboard->update(['description' => 'Saved dashboard description']);
        $this->assertSame($report->id, $dashboard->id, 'The fixture must exercise overlapping source IDs.');

        $url = AnalyticsFolderResource::getUrl('contents', ['record' => $folder]);
        $this->assertSame('/admin/analytics/collections/'.$folder->id, parse_url($url, PHP_URL_PATH));
        $this->get($url)->assertOk()->assertSee('Mixed collection')->assertSee('fi-ta', false)
            ->assertSee('Quarterly revenue')->assertSee('Sales overview')
            ->assertSee('Saved report description')->assertSee('Saved dashboard description')->assertDontSee('id="analytics-studio"', false);

        $component = Livewire::test(ListAnalyticsFolderItems::class, ['record' => (string) $folder->id])
            ->assertSuccessful()
            ->assertCountTableRecords(2)
            ->assertCanSeeTableRecords(['report:'.$report->id, 'dashboard:'.$dashboard->id])
            ->assertTableColumnStateSet('name', $report->name, 'report:'.$report->id)
            ->assertTableColumnStateSet('name', $dashboard->name, 'dashboard:'.$dashboard->id)
            ->assertTableColumnStateSet('item_type', 'report', 'report:'.$report->id)
            ->assertTableColumnStateSet('item_type', 'dashboard', 'dashboard:'.$dashboard->id)
            ->assertTableColumnFormattedStateSet('item_type', __('analytics.navigation.report'), 'report:'.$report->id)
            ->assertTableColumnFormattedStateSet('item_type', __('analytics.navigation.dashboard'), 'dashboard:'.$dashboard->id)
            ->assertTableActionHasUrl('open', AnalyticsReportEditor::getUrl(['record' => $report->id]), 'report:'.$report->id)
            ->assertTableActionHasUrl('open', AnalyticsDashboardEditor::getUrl(['record' => $dashboard->id]), 'dashboard:'.$dashboard->id)
            ->assertTableActionDoesNotExist('edit')
            ->assertTableActionDoesNotExist('delete');

        foreach ($component->instance()->getTableRecords() as $item) {
            $expectedUrl = $item->item_type === 'report'
                ? AnalyticsReportEditor::getUrl(['record' => $report->id])
                : AnalyticsDashboardEditor::getUrl(['record' => $dashboard->id]);
            $this->assertSame($expectedUrl, $component->instance()->getTable()->getRecordUrl($item));
        }

        $collections = Livewire::test(ListAnalyticsFolders::class);
        $this->assertSame($url, $collections->instance()->getTable()->getRecordUrl($folder));
    }

    public function test_collection_contents_exclude_other_folders_unfiled_items_and_foreign_owners_in_both_branches(): void
    {
        $folder = $this->folder('Requested collection');
        $otherFolder = $this->folder('Other collection');
        $other = User::factory()->create();
        $report = $this->report('Visible report', $folder);
        $dashboard = $this->dashboard('Visible dashboard', $folder);
        $foreignReport = $this->report('Private report', $folder, $other);
        $foreignDashboard = $this->dashboard('Private dashboard', $folder, $other);
        $otherReport = $this->report('Other folder report', $otherFolder);
        $otherDashboard = $this->dashboard('Other folder dashboard', $otherFolder);
        $unfiledReport = $this->report('Unfiled report');
        $unfiledDashboard = $this->dashboard('Unfiled dashboard');

        Livewire::test(ListAnalyticsFolderItems::class, ['record' => $folder->id])
            ->assertCountTableRecords(2)
            ->assertCanSeeTableRecords(['report:'.$report->id, 'dashboard:'.$dashboard->id])
            ->assertCanNotSeeTableRecords([
                'report:'.$foreignReport->id, 'dashboard:'.$foreignDashboard->id,
                'report:'.$otherReport->id, 'dashboard:'.$otherDashboard->id,
                'report:'.$unfiledReport->id, 'dashboard:'.$unfiledDashboard->id,
            ])
            ->searchTable('Private')->assertCountTableRecords(0);
    }

    public function test_collection_items_search_sort_and_type_filters_work_across_both_models(): void
    {
        $folder = $this->folder('Search collection');
        $report = $this->report('Needle report', $folder);
        $dashboard = $this->dashboard('Needle dashboard', $folder);
        $otherReport = $this->report('Unrelated report', $folder);
        $otherDashboard = $this->dashboard('Unrelated dashboard', $folder);
        $report->update(['updated_at' => '2026-01-01 10:00:00']);
        $dashboard->update(['updated_at' => '2026-01-01 12:00:00']);
        $otherReport->update(['updated_at' => '2026-01-01 11:00:00']);
        $otherDashboard->update(['updated_at' => '2026-01-01 09:00:00']);

        Livewire::test(ListAnalyticsFolderItems::class, ['record' => $folder->id])
            ->assertCanSeeTableRecords([
                'dashboard:'.$dashboard->id, 'report:'.$otherReport->id,
                'report:'.$report->id, 'dashboard:'.$otherDashboard->id,
            ], inOrder: true)
            ->searchTable('Needle')->assertCountTableRecords(2)
            ->assertCanSeeTableRecords(['report:'.$report->id, 'dashboard:'.$dashboard->id])
            ->assertCanNotSeeTableRecords(['report:'.$otherReport->id, 'dashboard:'.$otherDashboard->id])
            ->sortTable('name', 'asc')
            ->assertCanSeeTableRecords(['dashboard:'.$dashboard->id, 'report:'.$report->id], inOrder: true)
            ->sortTable('name', 'desc')
            ->assertCanSeeTableRecords(['report:'.$report->id, 'dashboard:'.$dashboard->id], inOrder: true)
            ->filterTable('item_type', 'report')->assertCountTableRecords(1)
            ->assertCanSeeTableRecords(['report:'.$report->id])->assertCanNotSeeTableRecords(['dashboard:'.$dashboard->id])
            ->filterTable('item_type', 'dashboard')->assertCountTableRecords(1)
            ->assertCanSeeTableRecords(['dashboard:'.$dashboard->id])->assertCanNotSeeTableRecords(['report:'.$report->id])
            ->searchTable('')->assertCountTableRecords(2)
            ->filterTable('item_type', null)->assertCountTableRecords(4);
    }

    public function test_collection_contents_paginate_a_mixed_result_and_reset_to_the_first_page_when_filtered(): void
    {
        $folder = $this->folder('Paged collection');
        $keys = [];
        for ($number = 1; $number <= 26; $number++) {
            $name = sprintf('Item %02d', $number);
            $item = $number % 2 ? $this->report($name, $folder) : $this->dashboard($name, $folder);
            $keys[] = ($number % 2 ? 'report:' : 'dashboard:').$item->id;
        }

        Livewire::test(ListAnalyticsFolderItems::class, ['record' => $folder->id])
            ->set('tableRecordsPerPage', 10)
            ->sortTable('name', 'asc')
            ->assertCountTableRecords(26)
            ->assertCanSeeTableRecords(array_slice($keys, 0, 10), inOrder: true)
            ->assertCanNotSeeTableRecords(array_slice($keys, 10))
            ->call('gotoPage', 2)
            ->assertCanSeeTableRecords(array_slice($keys, 10, 10), inOrder: true)
            ->assertCanNotSeeTableRecords([...array_slice($keys, 0, 10), ...array_slice($keys, 20)])
            ->filterTable('item_type', 'dashboard')
            ->assertCountTableRecords(13)
            ->assertCanSeeTableRecords(array_values(array_filter(array_slice($keys, 0, 20), fn (string $key) => str_starts_with($key, 'dashboard:'))), inOrder: true);
    }

    public function test_empty_collections_have_a_native_empty_state_and_reading_does_not_change_saved_items(): void
    {
        $folder = $this->folder('Empty collection');
        $this->get(AnalyticsFolderResource::getUrl('contents', ['record' => $folder]))->assertOk();
        Livewire::test(ListAnalyticsFolderItems::class, ['record' => $folder->id])
            ->assertSuccessful()->assertCountTableRecords(0)->assertSee('fi-ta-empty-state', false);

        $report = $this->report('Untouched report', $folder);
        $dashboard = $this->dashboard('Untouched dashboard', $folder);
        $reportBefore = $report->refresh()->getRawOriginal();
        $dashboardBefore = $dashboard->refresh()->getRawOriginal();
        $folderBefore = $folder->refresh()->getRawOriginal();
        Livewire::test(ListAnalyticsFolderItems::class, ['record' => $folder->id])
            ->searchTable('Untouched')->sortTable('name')->filterTable('item_type', 'report')
            ->assertCountTableRecords(1);

        $this->assertSame($reportBefore, $report->refresh()->getRawOriginal());
        $this->assertSame($dashboardBefore, $dashboard->refresh()->getRawOriginal());
        $this->assertSame($folderBefore, $folder->refresh()->getRawOriginal());
    }

    public function test_collection_contents_routes_and_livewire_hydration_reject_missing_foreign_or_revoked_collections(): void
    {
        $folder = $this->folder('Revocable collection');
        $other = User::factory()->create();
        $foreign = $this->folder('Private collection', $other);
        $this->report('Private report', $foreign, $other);
        $this->dashboard('Private dashboard', $foreign, $other);
        $this->get(AnalyticsFolderResource::getUrl('contents', ['record' => $foreign]))->assertNotFound();
        $this->get(AnalyticsFolderResource::getUrl('contents', ['record' => 999999]))->assertNotFound();

        $component = Livewire::test(ListAnalyticsFolderItems::class, ['record' => $folder->id])->assertSuccessful();
        $folder->update(['owner_id' => $other->id]);
        $this->expectException(ModelNotFoundException::class);
        $component->call('$refresh');
    }

    public function test_collection_identity_cannot_be_replaced_by_a_client_update(): void
    {
        $folder = $this->folder('Allowed collection');
        $foreign = $this->folder('Forbidden collection', User::factory()->create());
        $component = Livewire::test(ListAnalyticsFolderItems::class, ['record' => $folder->id])->assertSuccessful();

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set('folderId', $foreign->id);
    }
}

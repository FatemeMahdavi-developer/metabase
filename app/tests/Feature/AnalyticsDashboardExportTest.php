<?php

namespace Tests\Feature;

use App\Filament\Pages\AnalyticsDashboardView;
use App\Filament\Pages\AnalyticsSettings;
use App\Models\AnalyticsDashboard;
use App\Models\AnalyticsDashboardWidget;
use App\Models\AnalyticsReport;
use App\Models\Setting;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

class AnalyticsDashboardExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private AnalyticsDashboard $dashboard;

    private const PASSWORD = 'Export-password-123!';

    private const CSV = "\xEF\xBB\xBF\"متن\",\"value\"\r\n\"  پوشاک \",\"'=2+2\"\r\n\"a\"\"b,\n \",\"3\"\r\n";

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local', 'cache.default' => 'array']);
        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->actingAs($this->admin);
        $this->dashboard = AnalyticsDashboard::create(['owner_id' => $this->admin->id, 'name' => 'فروش نمونه', 'settings' => []]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }

    private function endpoint(?AnalyticsDashboard $dashboard = null): string
    {
        return '/analytics/api/dashboards/'.($dashboard ?? $this->dashboard)->id.'/export/zip';
    }

    private function reportWidget(string $key, ?AnalyticsDashboard $dashboard = null, array $settings = []): AnalyticsDashboardWidget
    {
        $report = AnalyticsReport::create([
            'owner_id' => $this->admin->id, 'name' => 'Report '.$key,
            'query_definition' => [], 'display' => 'bar', 'visualization_settings' => [],
        ]);

        return ($dashboard ?? $this->dashboard)->widgets()->create([
            'report_id' => $report->id, 'key' => $key, 'tab_key' => 'main', 'type' => 'report',
            'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4, 'settings' => $settings, 'click_behavior' => [],
        ]);
    }

    private function payload(AnalyticsDashboardWidget $widget): array
    {
        return ['widget_key' => $widget->key, 'csv' => self::CSV];
    }

    private function readArchive(string $content, ?string $password): array
    {
        $file = tempnam(sys_get_temp_dir(), 'analytics-export-test-');
        file_put_contents($file, $content);
        $archive = new ZipArchive;
        $opened = false;
        try {
            $this->assertTrue($archive->open($file));
            $opened = true;
            if ($password !== null) {
                $this->assertTrue($archive->setPassword($password));
            }

            return [
                'count' => $archive->numFiles,
                'name' => $archive->getNameIndex(0),
                'method' => $archive->statIndex(0)['encryption_method'] ?? null,
                // Missing and incorrect passwords intentionally fail extraction.
                'csv' => @$archive->getFromIndex(0),
            ];
        } finally {
            if ($opened) {
                $archive->close();
            }
            unlink($file);
        }
    }

    public function test_settings_are_native_filament_and_only_current_admin_can_change_password(): void
    {
        Livewire::test(AnalyticsSettings::class)
            ->assertSee('fi-fo-text-input', false)
            ->fillForm(['export_password' => self::PASSWORD, 'export_password_confirmation' => 'different'])
            ->call('save')->assertHasFormErrors(['export_password_confirmation' => 'same'])
            ->fillForm(['export_password' => self::PASSWORD, 'export_password_confirmation' => self::PASSWORD])
            ->call('save')->assertHasNoFormErrors()->assertSet('data.export_password', null);
        $this->assertSame(self::PASSWORD, Setting::exportPassword());
        $this->assertArrayNotHasKey('value', Setting::first()->toArray());
        $this->get('/admin/analytics/settings')->assertOk();

        $this->actingAs(User::factory()->create());
        $this->assertFalse(AnalyticsSettings::canAccess());
        $this->get('/admin/analytics/settings')->assertForbidden();
        Livewire::test(AnalyticsSettings::class)->assertForbidden();
    }

    public function test_settings_password_keeps_minimum_and_maximum_byte_validation(): void
    {
        Livewire::test(AnalyticsSettings::class)
            ->fillForm(['export_password' => 'short', 'export_password_confirmation' => 'short'])
            ->call('save')->assertHasFormErrors(['export_password' => 'min'])
            ->fillForm(['export_password' => str_repeat('ژ', 40), 'export_password_confirmation' => str_repeat('ژ', 40)])
            ->call('save')->assertHasFormErrors(['export_password'])
            ->fillForm(['export_password' => str_repeat('x', 72), 'export_password_confirmation' => str_repeat('x', 72)])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(str_repeat('x', 72), Setting::exportPassword());
    }

    public function test_existing_settings_migration_preserves_host_values_on_up_and_rollback(): void
    {
        Setting::create(['key' => 'existing_setting', 'value' => 'keep me']);
        $migration = require database_path('migrations/2026_11_23_100000_create_settings_table.php');
        $migration->up();
        $migration->down();
        $this->assertTrue(Schema::hasColumns('settings', ['key', 'value']));
        $this->assertDatabaseHas('settings', ['key' => 'existing_setting', 'value' => 'keep me']);
    }

    public function test_direct_download_needs_no_password_but_opening_the_csv_requires_the_settings_password(): void
    {
        Setting::setExportPassword(self::PASSWORD);
        $payload = $this->payload($this->reportWidget('encrypted'));
        $response = $this->postJson($this->endpoint(), $payload)->assertOk()
            ->assertHeader('Content-Type', 'application/zip')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $content = $response->getContent();
        $this->assertSame("PK\x03\x04", substr($content, 0, 4));
        $this->assertStringNotContainsString(self::PASSWORD, $content);
        $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.zip', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $withoutPassword = $this->readArchive($content, null);
        $this->assertSame(1, $withoutPassword['count']);
        $this->assertSame(ZipArchive::EM_AES_256, $withoutPassword['method']);
        $this->assertFalse($withoutPassword['csv']);
        $this->assertFalse($this->readArchive($content, 'incorrect-password')['csv']);
        $correct = $this->readArchive($content, self::PASSWORD);
        $this->assertSame('Report encrypted.csv', $correct['name']);
        $this->assertSame(self::CSV, $correct['csv']);
    }

    public function test_csv_bytes_are_preserved_including_whitespace_quotes_persian_bom_crlf_and_formula_prefix(): void
    {
        Setting::setExportPassword(self::PASSWORD);
        $payload = $this->payload($this->reportWidget('csv-content'));
        foreach ([self::CSV, " \t\"متن با فاصله\"\r\n  "] as $csv) {
            $content = $this->postJson($this->endpoint(), [...$payload, 'csv' => $csv])->assertOk()->getContent();
            $this->assertSame($csv, $this->readArchive($content, self::PASSWORD)['csv']);
        }
    }

    public function test_repeated_downloads_are_allowed_and_password_changes_only_affect_new_archives(): void
    {
        Setting::setExportPassword(self::PASSWORD);
        $payload = $this->payload($this->reportWidget('repeated'));
        $first = $this->postJson($this->endpoint(), $payload)->assertOk()->getContent();
        $this->postJson($this->endpoint(), $payload)->assertOk();
        $changed = 'Changed-export-password!';
        Setting::setExportPassword($changed);
        $second = $this->postJson($this->endpoint(), $payload)->assertOk()->getContent();
        $this->assertSame(self::CSV, $this->readArchive($first, self::PASSWORD)['csv']);
        $this->assertSame(self::CSV, $this->readArchive($second, $changed)['csv']);
        $this->assertFalse($this->readArchive($first, $changed)['csv']);
        $this->assertFalse($this->readArchive($second, self::PASSWORD)['csv']);
    }

    public function test_missing_legacy_or_corrupt_password_requires_admin_resave_and_never_returns_an_unprotected_file(): void
    {
        $payload = $this->payload($this->reportWidget('legacy'));
        $this->postJson($this->endpoint(), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('export')->assertJsonPath('errors.export.0', __('analytics.export.not_configured'));
        foreach ([Hash::make(self::PASSWORD), self::PASSWORD, 'encrypted:v1:corrupted'] as $value) {
            Setting::query()->updateOrCreate(['key' => Setting::EXPORT_PASSWORD], ['value' => $value]);
            $this->postJson($this->endpoint(), $payload)->assertUnprocessable()
                ->assertJsonValidationErrors('export')->assertJsonPath('errors.export.0', __('analytics.export.not_configured'));
            $this->assertSame($value, Setting::findOrFail(Setting::EXPORT_PASSWORD)->value);
        }
    }

    public function test_client_cannot_replace_the_settings_password_or_supply_an_old_grant(): void
    {
        Setting::setExportPassword(self::PASSWORD);
        $payload = $this->payload($this->reportWidget('client-password'));
        foreach (['password' => 'Client-password!', 'grant' => str_repeat('a', 64)] as $key => $value) {
            $this->postJson($this->endpoint(), [...$payload, $key => $value])->assertUnprocessable()->assertJsonValidationErrors($key);
        }
    }

    public function test_archive_and_inner_csv_filenames_use_server_card_title_then_report_name(): void
    {
        Setting::setExportPassword(self::PASSWORD);
        $widget = $this->reportWidget('sales', settings: ['title' => 'Card/Sales']);
        $payload = [...$this->payload($widget), 'name' => 'Forged title'];
        $response = $this->postJson($this->endpoint(), $payload)->assertOk();
        $this->assertStringContainsString('Card-Sales.zip', $response->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString('Forged', $response->headers->get('Content-Disposition'));
        $this->assertSame('Card-Sales.csv', $this->readArchive($response->getContent(), self::PASSWORD)['name']);
        $widget->update(['settings' => ['title' => '   ']]);
        $response = $this->postJson($this->endpoint(), $payload)->assertOk();
        $this->assertStringContainsString('Report sales.zip', rawurldecode($response->headers->get('Content-Disposition')));
        $this->assertSame('Report sales.csv', $this->readArchive($response->getContent(), self::PASSWORD)['name']);
    }

    public function test_foreign_missing_and_nonreport_widget_keys_cannot_export(): void
    {
        Setting::setExportPassword(self::PASSWORD);
        $valid = $this->reportWidget('valid');
        $other = AnalyticsDashboard::create(['owner_id' => $this->admin->id, 'name' => 'Other', 'settings' => []]);
        $foreign = $this->reportWidget('foreign-card', $other);
        $this->dashboard->widgets()->create([
            'key' => 'text-card', 'tab_key' => 'main', 'type' => 'text', 'content' => 'Notes',
            'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4, 'settings' => [], 'click_behavior' => [],
        ]);
        foreach ([$foreign->key, 'missing-card', 'text-card'] as $key) {
            $this->postJson($this->endpoint(), [...$this->payload($valid), 'widget_key' => $key])->assertNotFound();
        }
        $payload = $this->payload($valid);
        $valid->delete();
        $this->postJson($this->endpoint(), $payload)->assertNotFound();
    }

    public function test_malformed_widget_and_csv_payloads_are_rejected_before_export(): void
    {
        Setting::setExportPassword(self::PASSWORD);
        $payload = $this->payload($this->reportWidget('validation'));
        $missingKey = $payload;
        unset($missingKey['widget_key']);
        $this->postJson($this->endpoint(), $missingKey)->assertUnprocessable()->assertJsonValidationErrors('widget_key');
        foreach ([null, '', str_repeat('x', 81), ['nested']] as $key) {
            $this->postJson($this->endpoint(), [...$payload, 'widget_key' => $key])->assertUnprocessable()->assertJsonValidationErrors('widget_key');
        }
        foreach ([null, '', ['nested']] as $csv) {
            $this->postJson($this->endpoint(), [...$payload, 'csv' => $csv])->assertUnprocessable()->assertJsonValidationErrors('csv');
        }
        unset($payload['csv']);
        $this->postJson($this->endpoint(), $payload)->assertUnprocessable()->assertJsonValidationErrors('csv');
    }

    public function test_dashboard_viewer_can_download_without_knowing_password_but_nonmembers_and_guests_cannot(): void
    {
        Setting::setExportPassword(self::PASSWORD);
        $payload = $this->payload($this->reportWidget('viewer'));
        $viewer = User::factory()->create();
        $this->dashboard->members()->create(['user_id' => $viewer->id, 'role' => 'viewer']);
        $this->actingAs($viewer)->postJson($this->endpoint(), $payload)->assertOk();
        $this->actingAs(User::factory()->create())->postJson($this->endpoint(), $payload)->assertForbidden();
        auth()->logout();
        $this->postJson($this->endpoint(), $payload)->assertUnauthorized();
    }

    public function test_unicode_password_from_settings_opens_the_archive_and_a_different_password_does_not(): void
    {
        $password = 'رمز خروجی ۱۲۳!';
        Setting::setExportPassword($password);
        $content = $this->postJson($this->endpoint(), $this->payload($this->reportWidget('unicode')))->assertOk()->getContent();
        $this->assertSame(self::CSV, $this->readArchive($content, $password)['csv']);
        $this->assertFalse($this->readArchive($content, self::PASSWORD)['csv']);
    }

    public function test_old_password_form_and_unprotected_export_endpoints_are_unavailable(): void
    {
        $widget = $this->reportWidget('old-export');
        Livewire::test(AnalyticsDashboardView::class, ['record' => (string) $this->dashboard->id])
            ->call('openWorkbenchForm', 'dashboard_export', [], ['widget_key' => $widget->key], 'old-form')->assertStatus(422);
        foreach (['csv', 'svg', 'xlsx'] as $format) {
            $this->postJson('/analytics/api/dashboards/'.$this->dashboard->id.'/export/'.$format)->assertNotFound();
        }
    }
}

<?php

namespace Tests\Feature;

use App\Domain\Analytics\Drivers\ConnectionManager;
use App\Domain\Analytics\Filament\PanelActions;
use App\Filament\Pages\AnalyticsReportEditor;
use App\Filament\Pages\AnalyticsSettings;
use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\AnalyticsConnectionResource\Pages\ListAnalyticsConnections;
use App\Filament\Resources\AnalyticsDashboardResource\Pages\ListAnalyticsDashboards;
use App\Models\AnalyticsDashboard;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Filament\Facades\Filament;
use Filament\Pages\BasePage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class FilamentErrorNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local', 'cache.default' => 'array']);
        $this->actingAs(User::factory()->create(['email' => 'admin@example.com']));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        session()->forget('filament.notifications');
    }

    private function assertOneDangerNotification(): array
    {
        $notifications = session('filament.notifications', []);
        $this->assertCount(1, $notifications);
        $this->assertSame('danger', $notifications[0]['status']);

        return $notifications[0];
    }

    public function test_invalid_workbench_form_sends_one_native_notification_and_preserves_inline_errors(): void
    {
        Livewire::test(AnalyticsReportEditor::class, ['record' => 'new'])
            ->call('openWorkbenchForm', 'report', ['name' => '', 'add_to_dashboard' => false], [], 'notification-report')
            ->call('submitWorkbenchForm')
            ->assertHasFormErrors(['name' => 'required'], 'workbenchForm')
            ->assertNotDispatched('analytics-form-submitted');
        $notification = $this->assertOneDangerNotification();
        $this->assertSame('عملیات انجام نشد', $notification['title']);
        $this->assertNotSame('', $notification['body']);
    }

    public function test_settings_confirmation_errors_use_native_notification_and_keep_field_validation(): void
    {
        Livewire::test(AnalyticsSettings::class)
            ->fillForm(['export_password' => 'Valid-password-123!', 'export_password_confirmation' => 'Different-password!'])
            ->call('save')->assertHasFormErrors(['export_password_confirmation' => 'same']);
        $this->assertOneDangerNotification();
        $this->assertDatabaseMissing('settings', ['key' => 'export_password']);
    }

    public function test_connection_business_failure_keeps_its_existing_single_native_notification(): void
    {
        $this->mock(ConnectionManager::class)->shouldReceive('catalog')->once()
            ->andThrow(ValidationException::withMessages(['connection' => 'PostgreSQL test connection failed.']));
        Livewire::test(ListAnalyticsConnections::class)->callAction('create', data: [
            'name' => 'Unavailable PostgreSQL', 'driver' => 'pgsql', 'test_first' => true,
            'configuration' => ['host' => 'db', 'port' => 5432, 'database' => 'soar_app', 'username' => 'postgres', 'sslmode' => 'prefer'],
        ])->assertHasActionErrors(['connection']);
        $notification = $this->assertOneDangerNotification();
        $this->assertSame('ذخیره انجام نشد', $notification['title']);
        $this->assertSame('PostgreSQL test connection failed.', $notification['body']);
        $this->assertDatabaseMissing('analytics_connections', ['name' => 'Unavailable PostgreSQL']);
    }

    public function test_dashboard_copy_business_failure_sends_one_native_notification_without_copying_or_redirecting(): void
    {
        $dashboard = AnalyticsDashboard::create(['owner_id' => auth()->id(), 'name' => 'Original dashboard', 'settings' => []]);
        $this->partialMock(PanelActions::class)->shouldReceive('copyDashboard')->once()
            ->withArgs(fn (AnalyticsDashboard $record, bool $copyReports): bool => $record->is($dashboard) && ! $copyReports)
            ->andThrow(ValidationException::withMessages(['dashboard' => 'Copy operation rejected for test.']));

        Livewire::test(ListAnalyticsDashboards::class)
            ->callTableAction('copy', $dashboard, data: ['copy_reports' => false])
            ->assertHasNoTableActionErrors()->assertNoRedirect();

        $notification = $this->assertOneDangerNotification();
        $this->assertSame('عملیات انجام نشد', $notification['title']);
        $this->assertSame('Copy operation rejected for test.', $notification['body']);
        $this->assertDatabaseCount('analytics_dashboards', 1);
        $this->assertDatabaseHas('analytics_dashboards', ['id' => $dashboard->id, 'name' => 'Original dashboard']);
    }

    public function test_login_wrong_credentials_keep_inline_error_and_send_one_native_notification(): void
    {
        auth()->logout();
        $this->assertSame(Login::class, Filament::getPanel('admin')->getLoginRouteAction());
        Livewire::test(Login::class)
            ->fillForm(['email' => 'admin@example.com', 'password' => 'Incorrect-password!', 'remember' => false])
            ->call('authenticate')->assertHasFormErrors(['email']);
        $notification = $this->assertOneDangerNotification();
        $this->assertSame('ورود انجام نشد', $notification['title']);
        $this->assertSame(e(__('filament-panels::pages/auth/login.messages.failed')), $notification['body']);
        $this->assertGuest();
    }

    public function test_api_validation_does_not_store_a_second_notification_in_the_session(): void
    {
        $this->postJson('/analytics/api/connections', ['driver' => 'unsupported'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'driver']);
        $this->assertSame([], session('filament.notifications', []));
    }

    public function test_validation_notification_escapes_untrusted_messages_and_groups_duplicates_once(): void
    {
        $message = '<img src=x onerror=alert(1)> invalid value';
        (BasePage::$reportValidationErrorUsing)(ValidationException::withMessages([
            'first' => $message, 'second' => $message, 'third' => 'Another error',
        ]));
        $notification = $this->assertOneDangerNotification();
        $this->assertStringNotContainsString('<img', $notification['body']);
        $this->assertSame(1, substr_count($notification['body'], e($message)));
        $this->assertStringContainsString('Another error', $notification['body']);
    }

    public function test_existing_host_validation_callback_is_preserved(): void
    {
        $original = BasePage::$reportValidationErrorUsing;
        $custom = static function (ValidationException $exception): void {};
        BasePage::$reportValidationErrorUsing = $custom;
        try {
            (new AppServiceProvider($this->app))->boot();
            $this->assertSame($custom, BasePage::$reportValidationErrorUsing);
        } finally {
            BasePage::$reportValidationErrorUsing = $original;
        }
    }
}

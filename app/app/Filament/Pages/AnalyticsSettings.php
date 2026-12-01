<?php

namespace App\Filament\Pages;

use App\Domain\Analytics\Filament\PanelFormFields;
use App\Models\Setting;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\InteractsWithFormActions;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Gate;

class AnalyticsSettings extends Page
{
    use InteractsWithFormActions;

    protected static ?string $slug = 'analytics/settings';

    protected static string $view = 'filament.pages.analytics-settings';

    protected static ?int $navigationSort = 40;

    public ?array $data = [];

    public static function getNavigationGroup(): ?string
    {
        return __('analytics.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('analytics.export.settings_title');
    }

    public function getTitle(): string
    {
        return __('analytics.export.settings_title');
    }

    public static function canAccess(): bool
    {
        return Gate::allows('manage-analytics-settings');
    }

    public function mount(): void
    {
        Gate::authorize('manage-analytics-settings');
        $this->form->fill();
    }

    public function form(Form $form): Form
    {
        return $form->schema(PanelFormFields::floating([
            TextInput::make('export_password')->label(__('analytics.export.password_label'))
                ->password()->revealable()->autocomplete('new-password')->required()->minLength(8)->maxLength(72)
                ->rule(static fn (): \Closure => static function (string $attribute, mixed $value, \Closure $fail): void {
                    if (strlen($value) > 72) {
                        $fail(__('analytics.export.password_too_long'));
                    }
                })
                ->helperText(__('analytics.export.password_help'))->columnSpanFull(),
            TextInput::make('export_password_confirmation')->label(__('analytics.export.password_confirmation'))
                ->password()->autocomplete('new-password')->required()->same('export_password')->columnSpanFull(),
        ]))->statePath('data');
    }

    protected function getFormActions(): array
    {
        return [Action::make('save')->label(__('analytics.resources.actions.save'))->submit('save')];
    }

    public function save(): void
    {
        Gate::authorize('manage-analytics-settings');
        $data = $this->form->getState();
        Setting::setExportPassword($data['export_password']);
        $this->form->fill();
        Notification::make()->title(__('analytics.export.password_saved'))->success()->send();
    }
}

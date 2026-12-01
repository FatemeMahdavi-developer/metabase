<?php

namespace Tests\Feature;

use App\Filament\Pages\AnalyticsReportEditor;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class NativeAnalyticsJalaliFormsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.env' => 'local']);
        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }

    public function test_report_and_dashboard_date_fields_use_the_installed_jalali_picker_with_iso_state(): void
    {
        foreach ([
            ['filter', ['field' => 'ordered_at', 'operator' => 'eq', 'date_value' => '2026-11-08'], ['fields' => [['key' => 'ordered_at', 'label' => 'Order date', 'type' => 'date']]], 'date_value'],
            ['filter_value', ['value_mode' => 'range', 'date_from' => '2026-11-08', 'date_to' => '2026-11-09'], ['type' => 'date', 'operator' => 'between'], 'date_from'],
        ] as [$kind, $data, $context, $name]) {
            $component = Livewire::test(AnalyticsReportEditor::class, ['record' => 'new'])
                ->call('openWorkbenchForm', $kind, $data, $context, 'jalali-'.$kind);
            $field = $component->instance()->workbenchForm->getFlatFields(withHidden: true)[$name];
            $this->assertInstanceOf(DatePicker::class, $field);
            $this->assertSame('filament-jalali::components.jalali-datetimepicker', $field->getView());
            $this->assertSame('Y/m/d', $field->getDisplayFormat());
            $this->assertSame('Y-m-d', $field->getFormat());
            $this->assertSame(6, $field->getFirstDayOfWeek());
            $component->call('submitWorkbenchForm')->assertHasNoFormErrors()
                ->assertDispatched('analytics-form-submitted', fn ($event, $payload) => $payload['data'][$name] === '2026-11-08'
                    && $payload['dateLabels']['2026-11-08'] === '1405/08/17');
        }
    }

    public function test_date_lists_accept_jalali_and_persian_digits_without_changing_text_or_date_parts(): void
    {
        foreach ([
            ['filter', ['field' => 'ordered_at', 'operator' => 'in', 'value' => '۱۴۰۵/۰۸/۱۷، 1405/08/18'], ['fields' => [['key' => 'ordered_at', 'label' => 'Order date', 'type' => 'date']]], '2026-11-08, 2026-11-09'],
            ['filter_value', ['value_mode' => 'specific', 'value' => '1405/08/17, 1405/08/18'], ['type' => 'date', 'operator' => 'in'], '2026-11-08, 2026-11-09'],
            ['filter_value', ['value_mode' => 'specific', 'value' => '1405/08/17'], ['type' => 'text', 'operator' => 'eq'], '1405/08/17'],
            ['filter', ['field' => 'ordered_at', 'operator' => 'in', 'date_part' => 'month', 'value' => '1, 12'], ['fields' => [['key' => 'ordered_at', 'label' => 'Order date', 'type' => 'date']]], '1, 12'],
        ] as [$kind, $data, $context, $expected]) {
            Livewire::test(AnalyticsReportEditor::class, ['record' => 'new'])
                ->call('openWorkbenchForm', $kind, $data, $context, 'date-list-'.$kind)
                ->call('submitWorkbenchForm')->assertHasNoFormErrors()
                ->assertDispatched('analytics-form-submitted', fn ($event, $payload) => $payload['data']['value'] === $expected);
        }
        Livewire::test(AnalyticsReportEditor::class, ['record' => 'new'])
            ->call('openWorkbenchForm', 'filter_value', ['value_mode' => 'specific', 'value' => '1405/13/01'], ['type' => 'date', 'operator' => 'in'], 'invalid-jalali')
            ->call('submitWorkbenchForm')->assertHasFormErrors(['value'], 'workbenchForm')
            ->assertNotDispatched('analytics-form-submitted');
    }

    public function test_sql_date_parameters_have_a_unique_jalali_picker_and_dehydrate_an_iso_date(): void
    {
        $component = Livewire::test(AnalyticsReportEditor::class, ['record' => 'new'])
            ->call('openWorkbenchForm', 'parameters', ['parameters' => [
                ['key' => 'ordered', 'type' => 'date', 'default' => '2026-11-08', 'required' => true],
                ['key' => 'description', 'type' => 'text', 'default' => '2026-11-08', 'required' => false],
            ]], [], 'sql-date');
        $repeater = $component->instance()->workbenchForm->getFlatFields(withHidden: true)['parameters'];
        $containers = array_values($repeater->getChildComponentContainers());
        $dateFields = $containers[0]->getFlatFields(withHidden: true);
        $textFields = $containers[1]->getFlatFields(withHidden: true);
        $this->assertTrue($dateFields['date_default']->isVisible());
        $this->assertFalse($dateFields['default']->isVisible());
        $this->assertFalse($textFields['date_default']->isVisible());
        $this->assertTrue($textFields['default']->isVisible());
        $this->assertSame('filament-jalali::components.jalali-datetimepicker', $dateFields['date_default']->getView());
        $component->call('submitWorkbenchForm')->assertHasNoFormErrors()
            ->assertDispatched('analytics-form-submitted', fn ($event, $payload) => array_values($payload['data']['parameters'])[0]['date_default'] === '2026-11-08'
                && ! array_key_exists('default', array_values($payload['data']['parameters'])[0])
                && array_values($payload['data']['parameters'])[1]['default'] === '2026-11-08'
                && ! array_key_exists('date_default', array_values($payload['data']['parameters'])[1]));
    }
}

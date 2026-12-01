<?php

namespace App\Domain\Analytics\Filament;

use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;

/** Share panel field styling and Filament dropdowns across analytics forms. */
final class PanelFormFields
{
    /**
     * @param  array<Component>  $components
     * @return array<Component>
     */
    public static function floating(array $components): array
    {
        foreach ($components as $component) {
            if ($component instanceof Select) {
                // Browser option menus cannot inherit the shared panel hover styles.
                $component->native(false);
            }

            if ($component instanceof ColorPicker || $component instanceof TextInput || $component instanceof Select || $component instanceof Textarea || $component instanceof DatePicker) {
                $component->extraFieldWrapperAttributes(function ($component): array {
                    $value = $component->getState();
                    $hasValue = is_array($value) ? count($value) > 0 : $value !== null && $value !== '';
                    $statePath = Js::from($component->getStatePath())->toHtml();

                    // Keep labels usable when a host panel has an older/missing
                    // filament-forms bundle. Alpine and $wire come from Filament;
                    // reading the draft must not entangle or submit field state.
                    $state = <<<JS
                    {
                        init() {
                            this.\$el.closest('.fi-modal-window')?.parentElement?.classList.add('soar-form-modal');
                        },
                        get hasValue() {
                            const value = this.\$wire.\$get($statePath);
                            return Array.isArray(value) ? value.length > 0 : value !== null && value !== undefined && value !== '';
                        }
                    }
                    JS;

                    return [
                        'class' => 'soar-floating-field'.($component instanceof Select ? ' soar-floating-select' : '').($hasValue ? ' soar-floating-has-value' : ''),
                        'x-data' => new HtmlString($state),
                        'x-bind:class' => new HtmlString("{ 'soar-floating-has-value': hasValue }"),
                    ];
                }, merge: true);
            }

            self::floating($component->getChildComponents());
        }

        return $components;
    }
}

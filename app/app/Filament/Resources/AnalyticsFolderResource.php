<?php

namespace App\Filament\Resources;

use App\Domain\Analytics\Filament\PanelFormFields;
use App\Filament\Resources\AnalyticsFolderResource\Pages;
use App\Models\AnalyticsFolder;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AnalyticsFolderResource extends Resource
{
    protected static ?string $model = AnalyticsFolder::class;

    protected static ?string $slug = 'analytics/collections';

    protected static ?string $navigationIcon = null;

    protected static ?int $navigationSort = 25;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationGroup(): ?string
    {
        return __('analytics.navigation.group');
    }

    public static function getNavigationLabel(): string
    {
        return __('analytics.navigation.folders');
    }

    public static function getModelLabel(): string
    {
        return __('analytics.navigation.folder');
    }

    public static function getPluralModelLabel(): string
    {
        return __('analytics.navigation.folders');
    }

    public static function getEloquentQuery(): Builder
    {
        $owner = (int) Filament::auth()->id();

        return parent::getEloquentQuery()->where('owner_id', $owner)->withCount([
            'reports' => fn (Builder $query) => $query->where('owner_id', $owner),
            'dashboards' => fn (Builder $query) => $query->where('owner_id', $owner),
        ]);
    }

    public static function canEdit(Model $record): bool
    {
        return $record->owner_id === (int) Filament::auth()->id();
    }

    public static function canDelete(Model $record): bool
    {
        return static::canEdit($record);
    }

    public static function form(Form $form): Form
    {
        return $form->columns(1)->schema(PanelFormFields::floating([
            TextInput::make('name')->label(__('analytics.resources.actions.folder_name'))->required()->maxLength(100)->autofocus(),
        ]));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('analytics.resources.actions.folder_name'))->alignStart()->extraHeaderAttributes(['class' => 'text-start'])->searchable()->sortable()->wrap(),
                TextColumn::make('reports_count')->label(__('analytics.collections.columns.reports'))->sortable(),
                TextColumn::make('dashboards_count')->label(__('analytics.collections.columns.dashboards'))->sortable(),
                TextColumn::make('updated_at')->label(__('analytics.resources.columns.updated_at'))->jalaliDate('Y/m/d H:i')->extraCellAttributes(['dir' => 'ltr'])->sortable(),
            ])
            ->recordUrl(fn (AnalyticsFolder $record) => static::getUrl('contents', ['record' => $record]))
            ->actions([
                Tables\Actions\Action::make('contents')->label(__('analytics.collections.actions.contents'))->icon('heroicon-o-folder-open')
                    ->url(fn (AnalyticsFolder $record) => static::getUrl('contents', ['record' => $record])),
                Tables\Actions\EditAction::make()->label(__('analytics.collections.actions.edit'))->modalHeading(__('analytics.collections.actions.edit'))
                    ->using(function (AnalyticsFolder $record, array $data): AnalyticsFolder {
                        abort_unless(static::canEdit($record), 403);
                        $record->update(['name' => $data['name']]);

                        return $record;
                    }),
                Tables\Actions\DeleteAction::make()->label(__('analytics.resources.actions.delete'))
                    ->modalDescription(__('analytics.collections.delete_description')),
            ])
            ->defaultSort('name')
            ->emptyStateHeading(__('analytics.collections.empty.heading'))
            ->emptyStateDescription(__('analytics.collections.empty.description'));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAnalyticsFolders::route('/'),
            'contents' => Pages\ListAnalyticsFolderItems::route('/{record}'),
        ];
    }
}

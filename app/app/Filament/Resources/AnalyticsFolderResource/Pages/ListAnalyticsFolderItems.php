<?php

namespace App\Filament\Resources\AnalyticsFolderResource\Pages;

use App\Filament\Pages\AnalyticsDashboardEditor;
use App\Filament\Pages\AnalyticsReportEditor;
use App\Filament\Resources\AnalyticsFolderResource;
use App\Models\AnalyticsCollectionItem;
use App\Models\AnalyticsFolder;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

class ListAnalyticsFolderItems extends ListRecords
{
    protected static string $resource = AnalyticsFolderResource::class;

    #[Locked]
    public int $folderId;

    protected ?AnalyticsFolder $folder = null;

    public function mount(int|string|null $record = null): void
    {
        abort_unless(ctype_digit((string) $record), 404);
        $this->folderId = (int) $record;
        $this->getFolder();
        parent::mount();
    }

    public function hydrate(): void
    {
        $this->getFolder();
    }

    protected function getFolder(): AnalyticsFolder
    {
        return $this->folder ??= AnalyticsFolderResource::getEloquentQuery()->findOrFail($this->folderId);
    }

    public function getTitle(): string
    {
        return $this->getFolder()->name;
    }

    public function getSubheading(): ?string
    {
        return __('analytics.collections.contents.description');
    }

    public function getBreadcrumb(): ?string
    {
        return $this->getFolder()->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')->label(__('analytics.collections.actions.back'))->icon('heroicon-o-arrow-right')
                ->color('gray')->url(AnalyticsFolderResource::getUrl()),
        ];
    }

    protected function getTableQuery(): Builder
    {
        return AnalyticsCollectionItem::fromFolder($this->getFolder(), (int) Filament::auth()->id());
    }

    public function table(Table $table): Table
    {
        $types = ['report' => __('analytics.navigation.report'), 'dashboard' => __('analytics.navigation.dashboard')];

        return $table
            ->modelLabel(__('analytics.collections.contents.item'))
            ->pluralModelLabel(__('analytics.collections.contents.items'))
            ->columns([
                TextColumn::make('name')->label(__('analytics.collections.columns.name'))
                    ->alignStart()->extraHeaderAttributes(['class' => 'text-start'])->searchable()->sortable()->wrap()
                    ->description(fn (AnalyticsCollectionItem $record) => $record->description),
                TextColumn::make('item_type')->label(__('analytics.collections.columns.type'))->badge()->sortable()
                    ->formatStateUsing(fn (string $state) => $types[$state])
                    ->icon(fn (string $state) => $state === 'dashboard' ? 'heroicon-o-squares-2x2' : 'heroicon-o-document-chart-bar')
                    ->color(fn (string $state) => $state === 'dashboard' ? 'info' : 'primary'),
                TextColumn::make('updated_at')->label(__('analytics.resources.columns.updated_at'))->jalaliDate('Y/m/d H:i')->extraCellAttributes(['dir' => 'ltr'])->sortable(),
            ])
            ->filters([Tables\Filters\SelectFilter::make('item_type')->label(__('analytics.collections.columns.type'))->options($types)->native(false)])
            ->recordUrl(fn (AnalyticsCollectionItem $record) => $this->itemUrl($record))
            ->actions([
                Tables\Actions\Action::make('open')->label(__('analytics.resources.actions.open'))->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (AnalyticsCollectionItem $record) => $this->itemUrl($record)),
            ])
            ->defaultSort('updated_at', 'desc')
            ->emptyStateHeading(__('analytics.collections.contents.empty_heading'))
            ->emptyStateDescription(__('analytics.collections.contents.empty_description'));
    }

    protected function itemUrl(AnalyticsCollectionItem $record): string
    {
        return $record->item_type === 'dashboard'
            ? AnalyticsDashboardEditor::getUrl(['record' => $record->source_id])
            : AnalyticsReportEditor::getUrl(['record' => $record->source_id]);
    }
}

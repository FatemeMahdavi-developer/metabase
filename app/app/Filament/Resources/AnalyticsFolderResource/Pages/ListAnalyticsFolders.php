<?php

namespace App\Filament\Resources\AnalyticsFolderResource\Pages;

use App\Domain\Analytics\Filament\PanelActions;
use App\Filament\Resources\AnalyticsFolderResource;
use App\Models\AnalyticsFolder;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAnalyticsFolders extends ListRecords
{
    protected static string $resource = AnalyticsFolderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('analytics.resources.actions.new_folder'))->icon('heroicon-o-folder-plus')
                ->modalHeading(__('analytics.resources.actions.create_folder'))->modalSubmitActionLabel(__('analytics.resources.actions.create'))
                ->createAnother(false)
                ->using(function (array $data): AnalyticsFolder {
                    $created = app(PanelActions::class)->createFolder($data);

                    return AnalyticsFolder::findOrFail($created['id']);
                }),
        ];
    }
}

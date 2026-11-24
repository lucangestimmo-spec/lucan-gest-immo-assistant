<?php

namespace App\Filament\Resources\StrategyVersions\Pages;

use App\Filament\Resources\StrategyVersions\StrategyVersionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListStrategyVersions extends ListRecords
{
    protected static string $resource = StrategyVersionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}

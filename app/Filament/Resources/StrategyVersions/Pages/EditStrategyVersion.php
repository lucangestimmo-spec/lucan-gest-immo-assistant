<?php

namespace App\Filament\Resources\StrategyVersions\Pages;

use App\Filament\Resources\StrategyVersions\StrategyVersionResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditStrategyVersion extends EditRecord
{
    protected static string $resource = StrategyVersionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}

<?php

namespace App\Filament\Resources\StrategyVersions;

use App\Filament\Resources\StrategyVersions\Pages\CreateStrategyVersion;
use App\Filament\Resources\StrategyVersions\Pages\EditStrategyVersion;
use App\Filament\Resources\StrategyVersions\Pages\ListStrategyVersions;
use App\Filament\Resources\StrategyVersions\Schemas\StrategyVersionForm;
use App\Filament\Resources\StrategyVersions\Tables\StrategyVersionsTable;
use App\Models\StrategyVersion;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class StrategyVersionResource extends Resource
{
    protected static ?string $model = StrategyVersion::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function form(Schema $schema): Schema
    {
        return StrategyVersionForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return StrategyVersionsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStrategyVersions::route('/'),
            'create' => CreateStrategyVersion::route('/create'),
            'edit' => EditStrategyVersion::route('/{record}/edit'),
        ];
    }
}

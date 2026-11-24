<?php

namespace App\Filament\Resources\StrategyVersions\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;

class StrategyVersionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('version')
                    ->numeric(),
                Textarea::make('content')
                    ->required()
                    ->columnSpanFull(),
                TextInput::make('status')
                    ->required()
                    ->default('proposed'),
                Textarea::make('reason')
                    ->columnSpanFull(),
                Select::make('idea_id')
                    ->relationship('idea', 'title'),
                DateTimePicker::make('validated_at'),
            ]);
    }
}

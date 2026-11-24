<?php

namespace App\Filament\Resources\Ideas\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;

class IdeaForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('inbox_message_id')
                    ->relationship('inboxMessage', 'id'),
                Textarea::make('content')
                    ->required()
                    ->columnSpanFull(),
                TextInput::make('title'),
                TextInput::make('linked_project'),
                TextInput::make('reusable_assets'),
                Textarea::make('synergies')
                    ->columnSpanFull(),
                Textarea::make('dispersion_risk')
                    ->columnSpanFull(),
                Textarea::make('next_action')
                    ->columnSpanFull(),
                TextInput::make('score')
                    ->numeric(),
                Textarea::make('verdict')
                    ->columnSpanFull(),
                TextInput::make('status')
                    ->required()
                    ->default('nouvelle'),
                DateTimePicker::make('evaluated_at'),
            ]);
    }
}

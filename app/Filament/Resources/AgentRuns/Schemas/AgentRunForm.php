<?php

namespace App\Filament\Resources\AgentRuns\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;

class AgentRunForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('agent')
                    ->required(),
                TextInput::make('model')
                    ->required(),
                TextInput::make('input'),
                TextInput::make('output'),
                TextInput::make('input_tokens')
                    ->numeric(),
                TextInput::make('output_tokens')
                    ->numeric(),
                TextInput::make('duration_ms')
                    ->numeric(),
                Textarea::make('error')
                    ->columnSpanFull(),
            ]);
    }
}

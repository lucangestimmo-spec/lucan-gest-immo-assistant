<?php

namespace App\Filament\Resources\Tasks\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class TaskForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')
                    ->required(),
                Textarea::make('notes')
                    ->columnSpanFull(),
                Select::make('dossier_id')
                    ->relationship('dossier', 'name'),
                DateTimePicker::make('due_at'),
                Toggle::make('has_time')
                    ->required(),
                DateTimePicker::make('remind_at'),
                TextInput::make('status')
                    ->required()
                    ->default('ouverte'),
                TextInput::make('relance_step'),
                DateTimePicker::make('ladder_start_at'),
                TextInput::make('relance_count')
                    ->required()
                    ->numeric()
                    ->default(0),
                TextInput::make('postpone_count')
                    ->required()
                    ->numeric()
                    ->default(0),
                DateTimePicker::make('last_relance_at'),
                Textarea::make('abandon_reason')
                    ->columnSpanFull(),
                DateTimePicker::make('completed_at'),
            ]);
    }
}

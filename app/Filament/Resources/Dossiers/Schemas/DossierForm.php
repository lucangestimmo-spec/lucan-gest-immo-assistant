<?php

namespace App\Filament\Resources\Dossiers\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;

class DossierForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),
                TextInput::make('type'),
                TextInput::make('status')
                    ->required()
                    ->default('actif'),
                TextInput::make('crm_ref'),
                Textarea::make('notes')
                    ->columnSpanFull(),
            ]);
    }
}

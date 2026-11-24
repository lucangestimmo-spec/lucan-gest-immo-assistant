<?php

namespace App\Filament\Resources\InboxMessages\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;

class InboxMessageForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('telegram_message_id')
                    ->tel()
                    ->numeric(),
                TextInput::make('type')
                    ->required()
                    ->default('text'),
                Textarea::make('content')
                    ->columnSpanFull(),
                TextInput::make('raw'),
                TextInput::make('routed_to'),
                Textarea::make('reply')
                    ->columnSpanFull(),
                DateTimePicker::make('processed_at'),
                Textarea::make('error')
                    ->columnSpanFull(),
            ]);
    }
}

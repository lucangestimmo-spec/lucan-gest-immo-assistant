<?php

namespace App\Filament\Resources\InboxMessages;

use App\Filament\Resources\InboxMessages\Pages\CreateInboxMessage;
use App\Filament\Resources\InboxMessages\Pages\EditInboxMessage;
use App\Filament\Resources\InboxMessages\Pages\ListInboxMessages;
use App\Filament\Resources\InboxMessages\Schemas\InboxMessageForm;
use App\Filament\Resources\InboxMessages\Tables\InboxMessagesTable;
use App\Models\InboxMessage;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class InboxMessageResource extends Resource
{
    protected static ?string $model = InboxMessage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function form(Schema $schema): Schema
    {
        return InboxMessageForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InboxMessagesTable::configure($table);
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
            'index' => ListInboxMessages::route('/'),
            'create' => CreateInboxMessage::route('/create'),
            'edit' => EditInboxMessage::route('/{record}/edit'),
        ];
    }
}

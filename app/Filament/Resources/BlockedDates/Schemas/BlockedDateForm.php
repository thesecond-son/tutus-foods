<?php

namespace App\Filament\Resources\BlockedDates\Schemas;

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class BlockedDateForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('Name')
                ->placeholder('Christmas closure')
                ->required()
                ->maxLength(255),
            DatePicker::make('start_date')
                ->label('First closed day')
                ->native(false)
                ->displayFormat('j F Y')
                ->required(),
            DatePicker::make('end_date')
                ->label('Last closed day')
                ->helperText('Pickups and deliveries start again the day after this.')
                ->native(false)
                ->displayFormat('j F Y')
                ->afterOrEqual('start_date')
                ->required(),
            Toggle::make('blocks_pickup')
                ->label('No pickups on these days')
                ->helperText('These days are greyed out in the pickup calendar.')
                ->default(true),
            Toggle::make('blocks_delivery')
                ->label('No deliveries on these days')
                ->helperText('Customers can still order delivery and are told when it will be sent.')
                ->default(true),
            Textarea::make('customer_message')
                ->label('Message to customers (optional)')
                ->helperText('Shown at checkout while deliveries are paused. Leave empty to use: "Deliveries are paused until [date]. You can still order now: your order will be sent out from [date]."')
                ->rows(3)
                ->columnSpanFull(),
        ]);
    }
}

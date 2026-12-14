<?php

namespace App\Filament\Resources\BlockedDates\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class BlockedDatesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('start_date', 'desc')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('start_date')->label('From')->date('j M Y')->sortable(),
                TextColumn::make('end_date')->label('To')->date('j M Y')->sortable(),
                IconColumn::make('blocks_pickup')->label('No pickups')->boolean(),
                IconColumn::make('blocks_delivery')->label('No deliveries')->boolean(),
            ])
            ->recordActions([EditAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }
}

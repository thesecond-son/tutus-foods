<?php

namespace App\Filament\Widgets;

use App\Models\Product;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ProductsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 1;

    protected function getStats(): array
    {
        return [
            Stat::make('Total Products', Product::count())
                ->description('All products currently listed')
                ->color('success'),
        ];
    }

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        return $user && $user->hasRole('admin'); // only admins can see
    }
}

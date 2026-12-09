<?php

namespace App\Filament\Widgets;

use App\Models\Blog;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class BlogPostsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 9;

    protected function getStats(): array
    {
        return [
            Stat::make('Total Blog Posts', Blog::count())
                ->description('All blog posts currently listed')
                ->color('success'),
        ];
    }

    public static function canView(): bool
    {
        $user = Filament::auth()->user();

        return $user && $user->hasRole('admin'); // only admins can see
    }
}

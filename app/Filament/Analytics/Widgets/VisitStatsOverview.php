<?php

namespace App\Filament\Analytics\Widgets;

use App\Support\VisitAnalytics;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class VisitStatsOverview extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'Website visitors';

    protected ?string $description = 'Counted since 10 December 2026. A visitor is counted once per day. Bots and staff logged in to the admin are not counted.';

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $visits = VisitAnalytics::fromFilters($this->pageFilters);
        $now = $visits->summary();
        $before = $visits->previousPeriod()->summary();

        return [
            $this->compare(Stat::make('Visitors', number_format($now['visitors'])), $now['visitors'], $before['visitors']),
            $this->compare(Stat::make('Pages viewed', number_format($now['views'])), $now['views'], $before['views']),
            $this->compare(Stat::make('Blog post views', number_format($now['blog_views'])), $now['blog_views'], $before['blog_views']),
            Stat::make('Visitors who ordered', $now['buyers_percent'].'%')
                ->description('Paid orders compared with visitors'),
        ];
    }

    protected function compare(Stat $stat, int $now, int $before): Stat
    {
        if ($before === 0) {
            return $stat->description('Nothing in the previous period');
        }

        $change = round(($now - $before) / $before * 100);

        return $stat
            ->description(($change >= 0 ? 'Up ' : 'Down ').abs($change).'% on previous period ('.number_format($before).')')
            ->descriptionIcon($change >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
            ->color($change >= 0 ? 'success' : 'danger');
    }
}

<?php

namespace App\Filament\Analytics\Widgets;

use App\Support\SalesAnalytics;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class SalesStatsOverview extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected static bool $isDiscovered = false;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'Sales';

    protected function getColumns(): int
    {
        return 5;
    }

    protected function getStats(): array
    {
        $analytics = SalesAnalytics::fromFilters($this->pageFilters);
        $now = $analytics->summary();
        $before = $analytics->previousPeriod()->summary();
        $repeat = $analytics->repeatCustomers();
        $abandoned = $analytics->abandonedPayPal();

        return [
            $this->compare(Stat::make('Sales', $this->money($now['revenue'])), $now['revenue'], $before['revenue'], $this->money($before['revenue'])),
            $this->compare(Stat::make('Paid orders', number_format($now['orders'])), $now['orders'], $before['orders'], (string) $before['orders']),
            Stat::make('Average order', $this->money($now['average']))
                ->description('Average spend per paid order'),
            Stat::make('Returning customers', $repeat['percent'].'%')
                ->description($repeat['repeat'].' of '.$repeat['customers'].' customers ordered more than once'),
            Stat::make('Unfinished PayPal checkouts', (string) $abandoned['orders'])
                ->description($this->money($abandoned['value']).' started but never paid')
                ->color($abandoned['orders'] ? 'warning' : 'gray'),
        ];
    }

    protected function compare(Stat $stat, float $now, float $before, string $beforeLabel): Stat
    {
        if ($before == 0) {
            return $stat->description('Nothing in the previous period');
        }

        $change = round(($now - $before) / $before * 100);

        return $stat
            ->description(($change >= 0 ? 'Up ' : 'Down ').abs($change).'% on previous period ('.$beforeLabel.')')
            ->descriptionIcon($change >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
            ->color($change >= 0 ? 'success' : 'danger');
    }

    protected function money(float $value): string
    {
        return '£'.number_format($value, 2);
    }
}
